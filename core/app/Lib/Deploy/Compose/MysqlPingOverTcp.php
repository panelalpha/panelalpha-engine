<?php

namespace App\Lib\Deploy\Compose;

/**
 * A MySQL or MariaDB healthcheck that pings the server over TCP instead of its Unix socket.
 *
 * The official images initialise an empty datadir with a temporary server started with
 * `--skip-networking`: for a few seconds it answers on the socket only, then shuts down and the real
 * server starts listening on 3306. A socket ping (`mysqladmin ping`, or `-h localhost`, which the
 * client also takes as the socket) answers yes to that temporary server, so the service turns healthy
 * and a dependent gated on `condition: service_healthy` connects to `db:3306` while nothing listens
 * there, then fails (afaneca/myfin: Prisma's `P1001: Can't reach database server at db:3306`).
 *
 * Unhardened, Docker's first probe came after the 30s default interval, when the init was usually
 * over. A CPU-capped service with a healthcheck now gets a start period ({@see ServiceHardener}), and
 * during one Docker probes every 5s, so the probe regularly lands inside that window. Over 127.0.0.1
 * the temporary server is invisible. A refused login still counts as up: `mysqladmin ping` exits 0 on
 * "Access denied", so the user, password or host grant the check names does not matter.
 *
 * Left alone: a ping naming another host, a `--protocol` or a `--socket`, and anything else.
 */
final class MysqlPingOverTcp
{
    public const HOST = '127.0.0.1';

    private const BINARY = '#^(?:\S*/)?(?:mysqladmin|mariadb-admin)$#';

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    public static function apply(array $service): array
    {
        $check = $service['healthcheck'] ?? null;
        if (! is_array($check) || ! array_key_exists('test', $check)) {
            return $service;
        }
        $test = self::test($check['test']);
        if ($test !== null) {
            $service['healthcheck']['test'] = $test;
        }

        return $service;
    }

    /**
     * The healthcheck `test` pinging over TCP, or null when it is not a socket ping of MySQL/MariaDB.
     *
     * @return list<mixed>|string|null
     */
    public static function test(mixed $test): array|string|null
    {
        if (is_string($test)) {
            $shell = self::shell($test);

            return $shell === $test ? null : $shell;
        }
        if (! is_array($test) || ! array_is_list($test) || count($test) < 2 || ! is_string($test[0])) {
            return null;
        }
        $form = strtoupper($test[0]);
        if ($form === 'CMD-SHELL' && is_string($test[1])) {
            $shell = self::shell($test[1]);

            return $shell === $test[1] ? null : [$test[0], $shell, ...array_slice($test, 2)];
        }
        if ($form !== 'CMD' || ! is_string($test[1]) || preg_match(self::BINARY, $test[1]) !== 1) {
            return null;
        }
        $arguments = array_slice($test, 1);
        foreach ($arguments as $argument) {
            if (! is_string($argument)) {
                return null;
            }
        }
        /** @var list<string> $arguments */
        $tcp = self::arguments($arguments);

        return $tcp === null ? null : [$test[0], ...$tcp];
    }

    /**
     * One exec-form command line, binary first, pinging over TCP; null when it does not need to.
     *
     * @param  list<string>  $words
     * @return list<string>|null
     */
    private static function arguments(array $words): ?array
    {
        if (! in_array('ping', $words, true)) {
            return null;
        }
        foreach ($words as $word) {
            if (self::choosesTransport($word)) {
                return null;
            }
        }
        $count = count($words);
        for ($i = 1; $i < $count; $i++) {
            $word = $words[$i];
            $host = self::hostOption($word);
            if ($host === null) {
                continue;
            }
            if ($host === '') {
                $value = $words[$i + 1] ?? null;
                if ($value !== 'localhost') {
                    return null;
                }
                $words[$i + 1] = self::HOST;

                return $words;
            }
            if ($host !== 'localhost') {
                return null;
            }
            $words[$i] = substr($word, 0, -strlen('localhost')).self::HOST;

            return $words;
        }

        return [$words[0], '-h'.self::HOST, ...array_slice($words, 1)];
    }

    /** A shell command whose MySQL pings, each between `&&`, `||`, `;` or `|`, go over TCP. */
    private static function shell(string $command): string
    {
        $parts = preg_split('/(\|\||&&|;|\|)/', $command, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $command;
        }
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $parts[$index] = self::shellSegment($part);
            }
        }

        return implode('', $parts);
    }

    private static function shellSegment(string $segment): string
    {
        $binary = '(?<=^|\s)(?:\S*/)?(?:mysqladmin|mariadb-admin)(?=\s|$)';
        if (preg_match('#'.$binary.'#', $segment) !== 1 || preg_match('/(?<=^|\s)ping(?=\s|$)/', $segment) !== 1) {
            return $segment;
        }
        if (preg_match('/(?<=^|\s)(?:--protocol|--socket|-S)/', $segment) === 1) {
            return $segment;
        }
        $localhost = '/(?<=^|\s)(-h\s*|--host[=\s]\s*)([\'"]?)localhost\2(?=\s|$)/';
        if (preg_match($localhost, $segment) === 1) {
            return (string) preg_replace($localhost, '${1}${2}'.self::HOST.'${2}', $segment, 1);
        }
        if (preg_match('/(?<=^|\s)(?:-h|--host)/', $segment) === 1) {
            return $segment;
        }

        return (string) preg_replace('#('.$binary.')#', '$1 -h'.self::HOST, $segment, 1);
    }

    /** `--protocol`, `--socket` or `-S`: the author chose how to connect. */
    private static function choosesTransport(string $word): bool
    {
        return str_starts_with($word, '--protocol') || str_starts_with($word, '--socket') || str_starts_with($word, '-S');
    }

    /** The host a word sets: '' when it is in the next word, null when the word sets none. */
    private static function hostOption(string $word): ?string
    {
        if ($word === '-h' || $word === '--host') {
            return '';
        }
        if (str_starts_with($word, '--host=')) {
            return substr($word, strlen('--host='));
        }
        if (str_starts_with($word, '-h') && ! str_starts_with($word, '--')) {
            return substr($word, 2);
        }

        return null;
    }
}
