<?php

namespace App\Lib\Project;

/**
 * A project's PHP-FPM pool, LSPHP and Redis settings, read from the stored `key<separator>value` lines
 * and checked against what the runtime accepts; anything unset or unusable falls back to the defaults.
 */
final class RuntimeSettings
{
    /**
     * The pool's own identity and socket: the engine writes them for the account. A socket owner or mode of the
     * project's choosing locks the webserver out of PHP at the next php-fpm start.
     */
    public const FPM_RESERVED = [
        'listen', 'listen.owner', 'listen.group', 'listen.mode', 'listen.acl_users', 'listen.acl_groups',
        'user', 'group', 'chroot', 'prefix', 'include',
    ];

    private const FPM_PROCESS_MANAGERS = ['static', 'dynamic', 'ondemand'];

    /**
     * The pool settings php-fpm 7.4 to 8.4 all know, by the kind of value each takes: the pool is written for every
     * PHP version of the account, and php-fpm refuses the whole pool over a name or value it does not take.
     */
    private const FPM_DIRECTIVES = [
        'listen.backlog' => 'int', 'listen.allowed_clients' => 'string',
        'pm' => 'string', 'pm.max_children' => 'int', 'pm.start_servers' => 'int', 'pm.min_spare_servers' => 'int',
        'pm.max_spare_servers' => 'int', 'pm.max_requests' => 'int', 'pm.process_idle_timeout' => 'time',
        'pm.status_path' => 'string', 'ping.path' => 'string', 'ping.response' => 'string',
        'process.priority' => 'priority', 'process.dumpable' => 'bool',
        'request_terminate_timeout' => 'time', 'request_terminate_timeout_track_finished' => 'bool',
        'request_slowlog_timeout' => 'time', 'request_slowlog_trace_depth' => 'int', 'slowlog' => 'string',
        'rlimit_files' => 'int', 'rlimit_core' => 'rlimit', 'chdir' => 'string',
        'catch_workers_output' => 'bool', 'decorate_workers_output' => 'bool', 'clear_env' => 'bool',
        'security.limit_extensions' => 'string', 'access.log' => 'string', 'access.format' => 'string',
    ];

    /** Pool settings only newer php-fpm versions know, with the first that does. */
    private const FPM_DIRECTIVES_SINCE = [
        'pm.status_listen' => '8.0', 'pm.max_spawn_rate' => '8.1', 'access.suppress_path' => '8.2', 'listen.setfib' => '8.2',
    ];

    /** The `name[key]` settings php-fpm takes. */
    private const FPM_ARRAY_DIRECTIVES = ['env', 'php_value', 'php_flag', 'php_admin_value', 'php_admin_flag'];

    /** php-fpm reads its numbers into a C int. */
    private const FPM_INT_MAX = 2147483647;

    /** The least value php-fpm starts a pool with; start_servers 0 lets php-fpm pick it. */
    private const FPM_LEAST = [
        'pm.max_children' => 1,
        'pm.start_servers' => 0,
        'pm.min_spare_servers' => 1,
        'pm.max_spare_servers' => 1,
        'pm.max_requests' => 0,
    ];

    /**
     * Keys not checked pass through as written, except the reserved ones, which a pool stored before they were refused
     * may still hold.
     *
     * @return array<string,string>
     */
    public static function phpFpmPool(mixed $raw): array
    {
        $default = [
            'pm' => 'dynamic',
            'pm.max_children' => '5',
            'pm.start_servers' => '2',
            'pm.min_spare_servers' => '1',
            'pm.max_spare_servers' => '3',
            'pm.max_requests' => '0',
        ];
        if (empty($raw) || ! is_string($raw)) {
            return $default;
        }

        $parsed = array_filter(
            self::lines($raw, ' = '),
            static fn (string $name): bool => ! in_array(strtolower($name), self::FPM_RESERVED, true),
            ARRAY_FILTER_USE_KEY,
        );

        $validated = $default;
        if (
            array_key_exists('pm', $parsed)
            && in_array($parsed['pm'], self::FPM_PROCESS_MANAGERS)
        ) {
            $validated['pm'] = $parsed['pm'];
        }
        foreach (self::FPM_LEAST as $key => $least) {
            if (array_key_exists($key, $parsed) && filter_var($parsed[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $least]]) !== false) {
                $validated[$key] = $parsed[$key];
            }
        }

        return array_merge($parsed, $validated);
    }

    /**
     * Why stored php-fpm pool settings would stop the pool, or null: php-fpm refuses the whole pool over a process
     * manager it does not know, a count below its least, or dynamic spare counts that do not fit pm.max_children, and
     * every PHP request of the project then fails from its next rebuild. Checked as the pool gets them, over the defaults.
     */
    public static function phpFpmPoolProblem(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $parsed = self::lines($raw, ' = ');
        $pm = $parsed['pm'] ?? 'dynamic';
        if (! in_array($pm, self::FPM_PROCESS_MANAGERS, true)) {
            return "pm = {$pm} is not a process manager php-fpm knows: use static, dynamic or ondemand.";
        }
        foreach (self::FPM_LEAST as $key => $least) {
            if (array_key_exists($key, $parsed) && filter_var($parsed[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $least]]) === false) {
                return "{$key} = {$parsed[$key]} is refused by php-fpm: it takes a whole number of {$least} or more.";
            }
        }
        if ($pm !== 'dynamic') {
            return null;
        }

        $pool = self::phpFpmPool($raw);
        $children = (int) $pool['pm.max_children'];
        $start = (int) $pool['pm.start_servers'];
        $minSpare = (int) $pool['pm.min_spare_servers'];
        $maxSpare = (int) $pool['pm.max_spare_servers'];
        if ($minSpare > $children || $maxSpare > $children) {
            return "pm.min_spare_servers ({$minSpare}) and pm.max_spare_servers ({$maxSpare}) must not be greater than pm.max_children ({$children}).";
        }
        if ($maxSpare < $minSpare) {
            return "pm.max_spare_servers ({$maxSpare}) must not be less than pm.min_spare_servers ({$minSpare}).";
        }
        if ($start !== 0 && ($start < $minSpare || $start > $maxSpare)) {
            return "pm.start_servers ({$start}) must be between pm.min_spare_servers ({$minSpare}) and pm.max_spare_servers ({$maxSpare}).";
        }

        return null;
    }

    /**
     * Why php-fpm would refuse a pool over this setting, or null: as the end of a sentence about the line.
     */
    public static function fpmPoolLineProblem(string $name, string $value): ?string
    {
        if (preg_match('/^([a-z_]+)\[[^\]]+\]$/', $name, $m) === 1) {
            return in_array($m[1], self::FPM_ARRAY_DIRECTIVES, true)
                ? null
                : 'names no pool setting php-fpm knows: of the name[key] settings it takes only '
                    .implode(', ', self::FPM_ARRAY_DIRECTIVES).'.';
        }
        if (array_key_exists($name, self::FPM_DIRECTIVES_SINCE)) {
            return "sets \"{$name}\", which php-fpm before PHP ".self::FPM_DIRECTIVES_SINCE[$name].' does not know, and the '
                .'pool is written for every PHP version of the project, from 7.4.';
        }
        $kind = self::FPM_DIRECTIVES[$name] ?? null;
        if ($kind === null) {
            return "names no pool setting php-fpm knows: \"{$name}\" is not one, for example pm.max_children = 8.";
        }
        $expected = self::fpmValueExpected($kind, $value);

        return $expected === null ? null : "has a value php-fpm refuses for {$name}: it takes {$expected}.";
    }

    /** What a value of that kind has to be, or null when $value is one. */
    private static function fpmValueExpected(string $kind, string $value): ?string
    {
        $int = static fn (int $least, int $most): bool => preg_match('/^-?\d{1,10}$/D', $value) === 1
            && (int) $value >= $least && (int) $value <= $most;

        return match ($kind) {
            'int' => $int(-self::FPM_INT_MAX, self::FPM_INT_MAX) ? null : 'a whole number',
            'priority' => $int(-19, 20) ? null : 'a whole number from -19 to 20',
            'rlimit' => $value === 'unlimited' || $int(0, self::FPM_INT_MAX) ? null : 'a whole number, or unlimited',
            'bool' => in_array(strtolower($value), ['yes', 'no', 'on', 'off', 'true', 'false', '1', 'none'], true)
                ? null : 'yes or no',
            'time' => self::fpmSeconds($value) !== null ? null
                : 'a number of seconds, or of minutes, hours or days with m, h or d after it, at most '.self::FPM_INT_MAX.' seconds',
            default => null,
        };
    }

    private static function fpmSeconds(string $value): ?int
    {
        if (preg_match('/^(\d{1,10})([smhd]?)$/D', $value, $m) !== 1) {
            return null;
        }
        $seconds = (int) $m[1] * ['' => 1, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2]];

        return $seconds <= self::FPM_INT_MAX ? $seconds : null;
    }

    /**
     * Keys not checked pass through as written.
     *
     * @return array<string,string>
     */
    public static function lsphp(mixed $raw): array
    {
        $default = [
            'PHP_LSAPI_CHILDREN' => '35',
            'PHP_LSAPI_MAX_REQUESTS' => '5000',
        ];
        if (empty($raw) || ! is_string($raw)) {
            return $default;
        }

        $parsed = self::lines($raw, '=');

        $validated = $default;
        foreach (['PHP_LSAPI_CHILDREN' => 1, 'PHP_LSAPI_MAX_REQUESTS' => PHP_INT_MIN] as $key => $least) {
            if (array_key_exists($key, $parsed) && filter_var($parsed[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $least]]) !== false) {
                $validated[$key] = $parsed[$key];
            }
        }

        return array_merge($parsed, $validated);
    }

    /**
     * Why stored lsphp settings would not run as written, or null. PHP_LSAPI_CHILDREN is how many requests the
     * account's PHP serves at once; 0 or a negative count makes the vhost's cap 1.
     */
    public static function lsphpProblem(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $children = self::lines($raw, '=')['PHP_LSAPI_CHILDREN'] ?? null;
        if ($children === null || filter_var($children, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            return null;
        }

        return "PHP_LSAPI_CHILDREN={$children} is not a number of PHP workers: it is how many requests the project's PHP "
            .'serves at once, and takes a whole number of 1 or more, for example PHP_LSAPI_CHILDREN=35.';
    }

    /**
     * Unlike the two above, only the allowed keys come back.
     *
     * @return array<string,string>
     */
    public static function redis(mixed $raw): array
    {
        $default = self::redisDefaults();
        if (empty($raw) || ! is_string($raw)) {
            return $default;
        }

        $parsed = self::lines($raw, ' ');

        $validated = $default;
        foreach (self::redisAllowedKeys() as $key) {
            if (! array_key_exists($key, $parsed)) {
                continue;
            }
            $value = $parsed[$key];
            if (self::redisAccepts($key, $value)) {
                $validated[$key] = $value;
            }
        }

        return $validated;
    }

    /**
     * The first line of $raw that sets a key the engine applies to a value Redis would refuse, as a sentence; null
     * when there is none. {@see redis()} replaces such a value with the default, so it was stored and never used.
     */
    public static function redisProblem(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        foreach (self::lines($raw, ' ') as $key => $value) {
            if (in_array($key, self::redisAllowedKeys(), true) && ! self::redisAccepts($key, $value)) {
                return "{$key} {$value} is not a value Redis takes for {$key}: ".self::redisExpected($key).'.';
            }
        }

        return null;
    }

    private static function redisExpected(string $key): string
    {
        if (array_key_exists($key, self::REDIS_INT_RANGES)) {
            [$least, $most] = self::REDIS_INT_RANGES[$key];

            return "a whole number from {$least} to {$most}";
        }

        return match ($key) {
            'maxmemory' => 'a number of bytes, or of kb, mb or gb, for example maxmemory 256mb',
            'maxmemory-policy' => 'one of '.implode(', ', self::redisMaxmemoryPolicies()),
            'save' => 'pairs of seconds and changes, for example save 900 1 300 10, or save "" for no snapshots',
            'activedefrag' => 'no, since the bundled Redis is built without the allocator active defragmentation needs',
            default => 'yes or no',
        };
    }

    /** The ranges Redis 7 takes for its whole-number settings. */
    private const array REDIS_INT_RANGES = [
        'hz' => [0, 2147483647],
        'timeout' => [0, 2147483647],
        'maxmemory-samples' => [1, 64],
        'lfu-log-factor' => [0, 2147483647],
        'lfu-decay-time' => [0, 2147483647],
    ];

    /** @return array<string,string> */
    private static function redisDefaults(): array
    {
        return [
            'maxmemory' => '128mb',
            'maxmemory-policy' => 'allkeys-lru',
            'maxmemory-samples' => '5',
            'save' => '""',
            'hz' => '10',
            'timeout' => '0',
            'lazyfree-lazy-eviction' => 'no',
            'lazyfree-lazy-expire' => 'no',
            'activedefrag' => 'no',
            'lfu-log-factor' => '10',
            'lfu-decay-time' => '1',
        ];
    }

    /** @return list<string> */
    private static function redisAllowedKeys(): array
    {
        return [
            'maxmemory',
            'maxmemory-policy',
            'save',
            'hz',
            'timeout',
            'maxmemory-samples',
            'lazyfree-lazy-eviction',
            'lazyfree-lazy-expire',
            'activedefrag',
            'lfu-decay-time',
            'lfu-log-factor',
        ];
    }

    /** @return list<string> */
    private static function redisMaxmemoryPolicies(): array
    {
        return [
            'noeviction',
            'allkeys-lru',
            'volatile-lru',
            'allkeys-random',
            'volatile-random',
            'volatile-ttl',
            'allkeys-lfu',
            'volatile-lfu',
        ];
    }

    /**
     * Whether an allowed key's value is one Redis accepts: a value it refuses stops Redis at start, so it is left to
     * the default instead.
     */
    private static function redisAccepts(string $key, string $value): bool
    {
        if ($key === 'maxmemory-policy') {
            return in_array($value, self::redisMaxmemoryPolicies(), true);
        }
        if ($key === 'maxmemory') {
            return preg_match('/^\d{1,15}(?:[kmg]b?|b)?$/iD', $value) === 1;
        }
        if ($key === 'save') {
            return $value === '""' || preg_match('/^\d{1,10} \d{1,10}(?: \d{1,10} \d{1,10})*$/D', (string) preg_replace('/\s+/', ' ', $value)) === 1;
        }
        if (array_key_exists($key, self::REDIS_INT_RANGES)) {
            [$least, $most] = self::REDIS_INT_RANGES[$key];

            return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $least, 'max_range' => $most]]) !== false;
        }
        if ($key === 'activedefrag') {
            return $value === 'no';
        }
        if (in_array($key, ['lazyfree-lazy-eviction', 'lazyfree-lazy-expire'], true)) {
            return in_array($value, ['yes', 'no'], true);
        }

        return false;
    }

    /**
     * `key<separator>value` per line, key and value trimmed; a `#` comment line or a line without the separator is skipped,
     * a repeated key keeps its last.
     *
     * @return array<string,string>
     */
    private static function lines(string $raw, string $separator): array
    {
        $parsed = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#')) {
                continue;
            }
            $parts = explode($separator, $line, 2);
            if (count($parts) < 2) {
                continue;
            }
            $parsed[trim($parts[0])] = trim($parts[1]);
        }

        return $parsed;
    }
}
