<?php

namespace App\Lib\Deploy\Port;

/**
 * One entry of a Compose `ports:` or `expose:` list (`8080`, `"127.0.0.1:8080:80/tcp"`, `"${APP_PORT:-8090}:8000"`)
 * as its host and container port; a loopback binding publishes nothing, so it is no mapping. An entry naming only a
 * container port (`"8000"`) publishes on an ephemeral host port Docker picks, so its host port is not the one to route.
 */
final class PortMapping
{
    /** @var list<string> */
    private const LOOPBACK_HOSTS = ['127.0.0.1', '::1', 'localhost'];

    /** The highest TCP/UDP port: Docker refuses a mapping past it, so it is no port to route to. */
    private const MAX_PORT = 65535;

    /** `${VAR:?err}` or `${VAR?err}`: a variable Compose refuses to start without. */
    private const REQUIRED_VARIABLE = '\$\{[A-Za-z_][A-Za-z0-9_]*:?\?[^}]*\}';

    /**
     * @param  bool  $hostPortNamed  whether the entry names the host port it is published on; a bare container port
     *                               does not, and its `hostPort` is only the port the application listens on
     */
    private function __construct(
        public readonly int $hostPort,
        public readonly ?int $containerPort,
        public readonly bool $hostPortNamed = true,
    ) {}

    /**
     * @param  mixed  $mapping  one entry as Compose wrote it
     */
    public static function parse($mapping): ?self
    {
        if (is_int($mapping)) {
            return self::inRange($mapping) ? new self($mapping, null, false) : null;
        }
        if (is_array($mapping)) {
            return self::fromLongSyntax($mapping);
        }

        return is_string($mapping) ? self::fromString($mapping) : null;
    }

    /**
     * Whether the entry carries TCP, as one without a protocol does; `4000/udp` or `protocol: udp` never serves HTTP.
     *
     * @param  mixed  $mapping  one entry as Compose wrote it
     */
    public static function isTcp($mapping): bool
    {
        $protocol = match (true) {
            is_array($mapping) => $mapping['protocol'] ?? null,
            is_string($mapping) && str_contains($mapping, '/') => substr($mapping, strrpos($mapping, '/') + 1),
            default => null,
        };

        return ! is_string($protocol) || in_array(strtolower(trim($protocol)), ['', 'tcp'], true);
    }

    /**
     * `{target: 25000, published: "25000", host_ip: 127.0.0.1}`. Without
     * `published` it reads like a bare `25000`.
     *
     * @param  array<array-key, mixed>  $mapping
     */
    private static function fromLongSyntax(array $mapping): ?self
    {
        $hostIp = $mapping['host_ip'] ?? null;
        if (is_string($hostIp) && in_array(trim($hostIp, '[] '), self::LOOPBACK_HOSTS, true)) {
            return null;
        }
        $target = self::scalarPort($mapping['target'] ?? null);
        if (! self::inRange($target)) {
            return null;
        }
        $published = $mapping['published'] ?? null;
        if ($published === null || $published === '') {
            return new self($target, null, false);
        }
        if (is_string($published) && preg_match('/^\s*'.self::REQUIRED_VARIABLE.'\s*$/', $published) === 1) {
            return new self($target, $target);
        }
        $hostPort = self::scalarPort($published);

        return self::inRange($hostPort) ? new self($hostPort, $target) : null;
    }

    /** A port given as int or string, env defaults resolved; a range reads as its first port. */
    private static function scalarPort(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) ? self::portOf(EnvVarDefault::resolve($value)) : 0;
    }

    /**
     * Env-var defaults are resolved before the split, so `${APP_PORT:-8090}:8000` reads as `8090:8000`.
     */
    private static function fromString(string $mapping): ?self
    {
        $parts = self::splitFields(trim(EnvVarDefault::resolve(self::withRequiredHostPortDefaulted($mapping))));
        if (self::isLoopbackBinding($parts)) {
            return null;
        }

        $containerOnly = count($parts) === 1;
        $containerPort = self::portOf((string) end($parts));
        $parts[count($parts) - 1] = self::withoutProtocol((string) end($parts));
        if (count($parts) === 3) {
            array_shift($parts);
        }
        $hostPort = self::portOf((string) array_shift($parts));
        if ($containerPort !== 0 && ! self::inRange($containerPort)) {
            return null;
        }

        return self::inRange($hostPort) ? new self($hostPort, $containerPort ?: null, ! $containerOnly) : null;
    }

    /** 1-65535: `0:80`, `-1:80` and `65536:80` publish nothing Docker starts. */
    private static function inRange(int $port): bool
    {
        return $port > 0 && $port <= self::MAX_PORT;
    }

    /**
     * `${WEB_SERVER_PORT:?missing}:3000` has no default, but Compose will not start without it, so it is set;
     * the container port is the best guess, as the hardener defaults a bare `${PORT}:3000` (BorgWarehouse).
     */
    private static function withRequiredHostPortDefaulted(string $mapping): string
    {
        return (string) preg_replace_callback(
            '#'.self::REQUIRED_VARIABLE.'(?=:(\d+)(?:/[a-z]+)?\s*$)#',
            static fn (array $m): string => $m[1],
            $mapping
        );
    }

    /**
     * A compose port or volume entry's colon-separated fields. A colon inside
     * `${VAR:-default}` or a bracketed IPv6 host (`[::]:8080:80`) is not one.
     *
     * @return list<string>
     */
    public static function splitFields(string $port): array
    {
        $fields = [];
        $field = '';
        $depth = 0;
        $bracket = 0;
        foreach (str_split($port) as $char) {
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth = max(0, $depth - 1);
            } elseif ($char === '[') {
                $bracket++;
            } elseif ($char === ']') {
                $bracket = max(0, $bracket - 1);
            } elseif ($char === ':' && $depth === 0 && $bracket === 0) {
                $fields[] = $field;
                $field = '';

                continue;
            }
            $field .= $char;
        }
        $fields[] = $field;

        return $fields;
    }

    /**
     * @param  list<string>  $parts
     */
    private static function isLoopbackBinding(array $parts): bool
    {
        return count($parts) >= 2 && self::isLoopbackHost($parts[0]);
    }

    /** Whether a host is loopback, with an IPv6 address given bracketed or bare. */
    public static function isLoopbackHost(string $host): bool
    {
        return in_array(trim($host, '[] '), self::LOOPBACK_HOSTS, true);
    }

    private static function portOf(string $value): int
    {
        return (int) trim(self::withoutProtocol($value));
    }

    private static function withoutProtocol(string $value): string
    {
        return explode('/', $value)[0];
    }
}
