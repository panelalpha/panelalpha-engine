<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Port\ListeningSockets;

/**
 * A root Flask script judged by its own `app.run()`: whether `python <script>` listens where the engine can reach it, or the
 * application has to be served by Flask's CLI instead.
 *
 * The CLI only takes over when the script's address is certain not to work: loopback (Flask's default, a loopback literal, or
 * one as the default of an environment variable), or a literal port the engine does not forward to. Any other host keeps the
 * script, whatever port it takes: the container's HOST and PORT name the published address, and the engine follows an
 * application to another web port it binds. A host that cannot be read keeps it too. Arguments the CLI would drop, such as
 * `ssl_context`, are kept with the script, and dropped only where nothing could have reached it. A script too large or too
 * deeply nested to match is run as it is.
 */
final class FlaskScript
{
    private const GRAMMAR = '(?(DEFINE)'
        .'(?<string>\'(?:[^\'\\\\\n]|\\\\.)*+\'|"(?:[^"\\\\\n]|\\\\.)*+")'
        .'(?<group>[(\[{](?:[^()\[\]{}\'"]++|(?&string)|(?&group))*+[)\]}]))';

    /** The body of a top-level `__main__` block: what follows its colon, then every indented, blank or comment line. */
    private const MAIN_BLOCK = '/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:(.*+(?:\R(?:[ \t#].*+)?)*+)/m';

    /** HOST and HOSTNAME are left out, as the container sets both to the wildcard address. */
    private const LOOPBACK_HOST = '/^(?:(?:os\.)?(?:environ\.get|getenv)\(\s*[\'"](?!HOST(?:NAME)?[\'"])\w+[\'"]\s*,\s*)?'
        .'[\'"](?:(?i:localhost)|127(?:\.\d+){3}|::1|)[\'"]\s*\)?$/';

    private const WILDCARD_SOCKET = '00000000';

    /**
     * The application object Flask's CLI has to serve, or null when the script is to be run as it is: it holds no Flask
     * application, its `__main__` block does more than `<app>.run(...)`, or that call is reachable. With no `__main__` block and
     * no `<app>.run(...)` the script imports and exits, so the CLI serves it.
     */
    public static function callableForCli(string $contents, int $publishedPort): ?string
    {
        $code = (string) preg_replace('/(?:^|[ \t])#[^\n]*/m', '', $contents);
        if (preg_match('/^(app|application)\s*=\s*(?:flask\.)?Flask\s*\(/m', $code, $match) !== 1) {
            return null;
        }
        $calls = self::runCalls($code, $match[1]);
        if ($calls === null) {
            return null;
        }
        foreach ($calls as $call) {
            $arguments = self::arguments($call);
            if ($arguments === null || ! self::isUnreachable($arguments, $code, $publishedPort)) {
                return null;
            }
        }

        return $match[1];
    }

    /** @return list<string>|null the parenthesised arguments of each run call, null when the script does more than run or cannot be read */
    private static function runCalls(string $code, string $callable): ?array
    {
        $run = $callable.'\.run\s*(?<arguments>(?&group))';
        $hasMain = preg_match(self::MAIN_BLOCK, $code, $block);
        if ($hasMain === 1) {
            return preg_match('/'.self::GRAMMAR.'^\s*'.$run.'[\s;]*$/D', $block[1], $call) === 1
                ? [$call['arguments']]
                : null;
        }
        if ($hasMain === false || str_contains($code, '__main__')) {
            return null;
        }
        $mentioned = preg_match_all('/(?<![\w.])'.$callable.'\.run\b/', $code);
        $read = preg_match_all('/'.self::GRAMMAR.'(?<![\w.])'.$run.'/', $code, $calls);

        return $read === false || $read !== $mentioned ? null : $calls['arguments'];
    }

    /**
     * @return array<int|string, string>|null positional arguments by index, keyword ones by name, an unpacked one under `*`;
     *                                        null when they cannot be read
     */
    private static function arguments(string $call): ?array
    {
        $read = preg_match_all(
            '/'.self::GRAMMAR.'(?:[^,()\[\]{}\'"]++|(?&string)|(?&group))++/',
            substr($call, 1, -1),
            $matches
        );
        if ($read === false) {
            return null;
        }
        $arguments = [];
        foreach (array_filter(array_map(trim(...), $matches[0]), static fn (string $part): bool => $part !== '') as $part) {
            $isKeyword = preg_match('/^(\w+)\s*=(?!=)\s*(.+)$/s', $part, $keyword);
            if ($isKeyword === false) {
                return null;
            }
            if ($part[0] === '*') {
                $arguments['*'] = $part;
            } elseif ($isKeyword === 1) {
                $arguments[$keyword[1]] = $keyword[2];
            } else {
                $arguments[] = $part;
            }
        }

        return $arguments;
    }

    /** @param  array<int|string, string>  $arguments */
    private static function isUnreachable(array $arguments, string $code, int $publishedPort): bool
    {
        $host = $arguments['host'] ?? $arguments[0] ?? null;
        if ($host === null && isset($arguments['*'])) {
            return false;
        }
        $host = self::value($host ?? 'None', $code);
        if ($host === 'None' || preg_match(self::LOOPBACK_HOST, $host) === 1) {
            return true;
        }
        $port = self::value($arguments['port'] ?? $arguments[1] ?? '', $code);

        return preg_match('/^(?:int\(\s*)?[\'"]?(\d+)[\'"]?\s*\)?$/', $port, $literal) === 1
            && ! self::isForwarded((int) $literal[1], $publishedPort);
    }

    /** The expression, or what the one assignment to it holds when it is a plain name. */
    private static function value(string $expression, string $code): string
    {
        if (preg_match('/^[A-Za-z_]\w*$/', $expression) === 1
            && preg_match_all('/^[ \t]*'.$expression.'[ \t]*(?::[^=\n]+)?=(?!=)(.+)$/m', $code, $assigned) === 1
        ) {
            return trim($assigned[1][0]);
        }

        return $expression;
    }

    private static function isForwarded(int $port, int $publishedPort): bool
    {
        return $port === $publishedPort || ListeningSockets::rankedAppPorts(
            [['addr' => self::WILDCARD_SOCKET, 'port' => $port]],
            $publishedPort
        ) !== [];
    }
}
