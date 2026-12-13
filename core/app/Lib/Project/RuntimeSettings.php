<?php

namespace App\Lib\Project;

/**
 * A project's PHP-FPM pool, LSPHP and Redis settings, read from the stored `key<separator>value` lines
 * and checked against what the runtime accepts; anything unset or unusable falls back to the defaults.
 */
final class RuntimeSettings
{
    /**
     * Keys not checked pass through as written.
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

        $parsed = self::lines($raw, ' = ');

        $validated = $default;
        if (
            array_key_exists('pm', $parsed)
            && in_array($parsed['pm'], ['static', 'dynamic', 'ondemand'])
        ) {
            $validated['pm'] = $parsed['pm'];
        }
        foreach (['pm.max_children', 'pm.start_servers', 'pm.min_spare_servers', 'pm.max_spare_servers', 'pm.max_requests'] as $key) {
            if (array_key_exists($key, $parsed) && filter_var($parsed[$key], FILTER_VALIDATE_INT) !== false) {
                $validated[$key] = $parsed[$key];
            }
        }

        return array_merge($parsed, $validated);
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

    /** Whether an allowed key's value is one Redis accepts; `maxmemory` and `save` take anything. */
    private static function redisAccepts(string $key, string $value): bool
    {
        if ($key === 'maxmemory-policy') {
            return in_array($value, self::redisMaxmemoryPolicies());
        }
        if (in_array($key, ['hz', 'timeout', 'maxmemory-samples', 'lfu-decay-time', 'lfu-log-factor'])) {
            return filter_var($value, FILTER_VALIDATE_INT) !== false;
        }
        if (in_array($key, ['lazyfree-lazy-eviction', 'lazyfree-lazy-expire', 'activedefrag'])) {
            return in_array($value, ['yes', 'no']);
        }

        return true;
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
