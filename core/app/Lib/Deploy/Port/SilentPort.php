<?php

namespace App\Lib\Deploy\Port;

/**
 * Why a running container does not answer on its published port ("Connection reset by peer": nothing
 * listens behind it), from what its process listens on in /proc/net/tcp. No Laravel dependencies.
 */
final class SilentPort
{
    /** 127.0.0.11, Docker's embedded DNS, as /proc/net/tcp prints it. */
    private const DOCKER_DNS = '0B00007F';

    /**
     * The running containers that publish one of $hostPorts, from
     * `docker compose ps --format json` (one array, or one object per line).
     *
     * @param  list<int>  $hostPorts
     * @return list<array{name: string, service: string, published: int, target: int}>
     */
    public static function publishers(string $psJson, array $hostPorts): array
    {
        $found = [];
        foreach (self::rows($psJson) as $row) {
            if (strtolower((string) ($row['State'] ?? '')) !== 'running') {
                continue;
            }
            $name = (string) ($row['Name'] ?? '');
            foreach ((array) ($row['Publishers'] ?? []) as $publisher) {
                $published = (int) ($publisher['PublishedPort'] ?? 0);
                $target = (int) ($publisher['TargetPort'] ?? 0);
                if ($name === '' || $target <= 0 || ! in_array($published, $hostPorts, true)) {
                    continue;
                }
                $found[$name.':'.$target] = [
                    'name' => $name,
                    'service' => (string) ($row['Service'] ?? $name),
                    'published' => $published,
                    'target' => $target,
                ];
            }
        }

        return array_values($found);
    }

    /**
     * The host ports the running containers publish other than $hostPorts, as `<service> on <port>`: what the stack
     * serves on when the project is routed to a port none of them publishes.
     *
     * @param  list<int>  $hostPorts
     * @return list<string>
     */
    public static function publishedElsewhere(string $psJson, array $hostPorts): array
    {
        $found = [];
        foreach (self::rows($psJson) as $row) {
            if (strtolower((string) ($row['State'] ?? '')) !== 'running') {
                continue;
            }
            $service = (string) ($row['Service'] ?? $row['Name'] ?? '');
            foreach ((array) ($row['Publishers'] ?? []) as $publisher) {
                $published = (int) ($publisher['PublishedPort'] ?? 0);
                if ($service !== '' && $published > 0 && ! in_array($published, $hostPorts, true)) {
                    $found[] = "{$service} on {$published}";
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * One sentence for one container, from what it is listening on.
     *
     * @param  list<array{addr: string, port: int}>  $sockets
     */
    public static function diagnose(string $service, int $published, int $target, array $sockets): string
    {
        $internal = self::loopbackElsewhere($sockets, $target);
        $sockets = self::relevant($sockets, $target);
        if ($sockets === [] && $internal !== []) {
            return "{$service} listens only on ".implode(', ', $internal)." on 127.0.0.1, inside its container, not on {$target}: "
                ."it is still starting, or it has to listen on 0.0.0.0:{$target}.";
        }
        if ($sockets === []) {
            return "{$service} is running but listens on no TCP port yet: it is still starting, "
                .'or waiting for something it needs.';
        }

        $onTarget = array_values(array_filter($sockets, static fn (array $s): bool => (int) $s['port'] === $target));
        if ($onTarget !== []) {
            foreach ($onTarget as $socket) {
                if (! ListeningSockets::isLoopback((string) $socket['addr'])) {
                    return "{$service} listens on {$target}, but did not answer HTTP there: it may expect "
                        .'HTTPS, or another protocol.';
                }
            }

            return "{$service} listens on {$target} on 127.0.0.1 only, inside its container, so connections "
                .'from outside it are refused. It has to listen on 0.0.0.0.';
        }

        $ports = array_values(array_unique(array_map(static fn (array $s): int => (int) $s['port'], $sockets)));
        sort($ports);
        $where = $target === $published ? "{$target}" : "{$target} (published as {$published})";

        return "{$service} listens on ".implode(', ', $ports).", not on {$where}.";
    }

    /**
     * Nothing bound yet that could be the answer: the process is still
     * starting, or waiting for something it needs.
     *
     * @param  list<array{addr: string, port: int}>  $sockets
     */
    public static function listensOnNothing(array $sockets, int $target): bool
    {
        return self::relevant($sockets, $target) === [];
    }

    /**
     * Still starting by that measure, but already listening on loopback on another port: an internal port opened before
     * the public one, or an app that will never bind the one checked, so it is waited for briefly.
     *
     * @param  list<array{addr: string, port: int}>  $sockets
     */
    public static function listensOnlyOnLoopbackElsewhere(array $sockets, int $target): bool
    {
        return self::listensOnNothing($sockets, $target) && self::loopbackElsewhere($sockets, $target) !== [];
    }

    /**
     * A loopback listener on another port is the app's own internals or
     * Docker's embedded DNS (127.0.0.11, a random port), never the answer.
     *
     * @param  list<array{addr: string, port: int}>  $sockets
     * @return list<array{addr: string, port: int}>
     */
    private static function relevant(array $sockets, int $target): array
    {
        return array_values(array_filter(
            $sockets,
            static fn (array $s): bool => (int) $s['port'] === $target
                || ! ListeningSockets::isLoopback((string) $s['addr'])
        ));
    }

    /**
     * The loopback ports other than $target the process listens on, without Docker's embedded DNS on 127.0.0.11.
     *
     * @param  list<array{addr: string, port: int}>  $sockets
     * @return list<int>
     */
    private static function loopbackElsewhere(array $sockets, int $target): array
    {
        $ports = [];
        foreach ($sockets as $socket) {
            $addr = strtoupper((string) $socket['addr']);
            if ((int) $socket['port'] !== $target && $addr !== self::DOCKER_DNS && ListeningSockets::isLoopback($addr)) {
                $ports[] = (int) $socket['port'];
            }
        }
        $ports = array_values(array_unique($ports));
        sort($ports);

        return $ports;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(string $psJson): array
    {
        $whole = json_decode(trim($psJson), true);
        if (is_array($whole) && array_is_list($whole)) {
            return array_values(array_filter($whole, is_array(...)));
        }
        $rows = [];
        foreach (preg_split('/\R/', $psJson) ?: [] as $line) {
            $decoded = json_decode(trim($line), true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }

        return $rows;
    }
}
