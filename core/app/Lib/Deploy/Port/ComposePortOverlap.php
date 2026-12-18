<?php

namespace App\Lib\Deploy\Port;

/**
 * Two services of one compose file publishing the same host port, or one service run as several copies (`scale:`,
 * `deploy.replicas:`) that each publish it: Docker starts the first, refuses the next with "port is already
 * allocated", and the deploy fails with half the new stack running and the service that serves the site never
 * created. Freeing the port and starting again cannot help, since the run file itself asks for it twice. Found in the
 * run file before `up`, so nothing is started.
 *
 * Only what is certain is reported: a port given by a variable (whose default the environment may replace), a loopback
 * binding (which {@see PortMapping} reads as publishing nothing), a bare container port (an ephemeral host port) or a
 * service that does not run beside the others is skipped, and two bindings overlap only on the same protocol and the
 * same host address or a wildcard one.
 */
final class ComposePortOverlap
{
    /** A range wider than this is read as no binding: the check is a backstop, not a port allocator. */
    private const MAX_RANGE = 65535;

    /**
     * The first host port two services both publish, or that the copies of one service would all publish, or null.
     * For copies of one service both names are that service's and `copies` says how many run.
     *
     * @param  array<array-key, mixed>  $compose  a decoded run file
     * @return ?array{port: int, protocol: string, services: array{0: string, 1: string}, copies?: int}
     */
    public static function first(array $compose): ?array
    {
        $services = is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $seen = [];
        $finished = self::finishedBeforeOthersStart($services);
        foreach ($services as $name => $service) {
            if (! is_array($service) || ! is_array($service['ports'] ?? null)
                || ! self::isStarted($service) || in_array((string) $name, $finished, true)) {
                continue;
            }
            $own = [];
            $copies = self::copies($service);
            foreach ($service['ports'] as $entry) {
                foreach (self::bindings($entry) as $binding) {
                    if ($copies > $binding['to'] - $binding['from'] + 1) {
                        return [
                            'port' => $binding['from'],
                            'protocol' => $binding['protocol'],
                            'services' => [(string) $name, (string) $name],
                            'copies' => $copies,
                        ];
                    }
                    foreach ($seen as $other) {
                        if ($other['service'] !== (string) $name && self::overlap($binding, $other)) {
                            return [
                                'port' => max($binding['from'], $other['from']),
                                'protocol' => $binding['protocol'],
                                'services' => [$other['service'], (string) $name],
                            ];
                        }
                    }
                    $own[] = $binding + ['service' => (string) $name];
                }
            }
            $seen = [...$seen, ...$own];
        }

        return null;
    }

    /**
     * A service with `profiles:` (a CPU and a GPU variant of one server) or scaled to none is not started by `up`.
     *
     * @param  array<array-key, mixed>  $service
     */
    private static function isStarted(array $service): bool
    {
        $deploy = is_array($service['deploy'] ?? null) ? $service['deploy'] : [];

        return ($service['profiles'] ?? []) === []
            && ! in_array($service['scale'] ?? $deploy['replicas'] ?? 1, [0, '0'], true);
    }

    /**
     * How many copies of the service `up` starts: `scale:`, else `deploy.replicas:`, else one. A count the file gives
     * by a variable or in a form compose would refuse is read as one: only a certain overlap is reported.
     *
     * @param  array<array-key, mixed>  $service
     */
    private static function copies(array $service): int
    {
        $deploy = is_array($service['deploy'] ?? null) ? $service['deploy'] : [];
        $count = $service['scale'] ?? $deploy['replicas'] ?? 1;
        if (is_string($count) && preg_match('/^\d+$/', trim($count)) === 1) {
            $count = (int) trim($count);
        }

        return is_int($count) && $count > 1 ? $count : 1;
    }

    /**
     * The services another one waits to see completed, such as a migration that shares the app's `ports:` through a
     * YAML anchor: each has given its port back by then.
     *
     * @param  array<array-key, mixed>  $services
     * @return list<string>
     */
    private static function finishedBeforeOthersStart(array $services): array
    {
        $finished = [];
        foreach ($services as $service) {
            $dependencies = is_array($service) && is_array($service['depends_on'] ?? null) ? $service['depends_on'] : [];
            foreach ($dependencies as $name => $dependency) {
                if (is_array($dependency) && ($dependency['condition'] ?? null) === 'service_completed_successfully') {
                    $finished[] = (string) $name;
                }
            }
        }

        return $finished;
    }

    /** The refusal's sentence; $copies above one names the copies of the one service $first and $second both are. */
    public static function sentence(int $port, string $first, string $second, int $copies = 1): string
    {
        if ($first === $second && $copies > 1) {
            return "The compose file runs {$copies} copies of the '{$first}' service, and each would publish host port {$port}, "
                .'which only one of them can hold. Run a service that publishes a fixed host port as one copy (drop its '
                .'`scale:` or set `deploy.replicas: 1`), then deploy again.';
        }

        return "The compose file publishes host port {$port} in both the '{$first}' and the '{$second}' service, "
            .'and only one of them can hold it. Publish each host port from one service only, then deploy again.';
    }

    /**
     * @param  array{from: int, to: int, host: string, protocol: string}  $a
     * @param  array{from: int, to: int, host: string, protocol: string}  $b
     */
    private static function overlap(array $a, array $b): bool
    {
        return $a['protocol'] === $b['protocol']
            && ($a['host'] === '' || $b['host'] === '' || $a['host'] === $b['host'])
            && $a['from'] <= $b['to'] && $b['from'] <= $a['to'];
    }

    /**
     * The host ports one `ports:` entry publishes; none when they cannot be known for sure.
     *
     * @return list<array{from: int, to: int, host: string, protocol: string}>
     */
    private static function bindings(mixed $entry): array
    {
        if (is_array($entry)) {
            $published = $entry['published'] ?? null;
            $host = is_string($entry['host_ip'] ?? null) ? $entry['host_ip'] : '';
            $protocol = is_string($entry['protocol'] ?? null) ? $entry['protocol'] : 'tcp';

            return is_int($published) || is_string($published)
                ? self::binding((string) $published, $host, $protocol)
                : [];
        }
        // A variable's default is only what Compose uses when the project's environment does not set it.
        if (! is_string($entry) || str_contains($entry, '$')) {
            return [];
        }

        $fields = PortMapping::splitFields(trim($entry));
        if (count($fields) < 2) {
            return [];
        }
        $container = (string) array_pop($fields);
        $protocol = str_contains($container, '/') ? substr($container, strrpos($container, '/') + 1) : 'tcp';
        $published = (string) array_pop($fields);
        $host = $fields === [] ? '' : (string) array_pop($fields);

        return self::binding($published, $host, $protocol);
    }

    /** @return list<array{from: int, to: int, host: string, protocol: string}> */
    private static function binding(string $published, string $host, string $protocol): array
    {
        $published = trim($published);
        $host = trim($host, "[] \t");
        if ($published === '' || str_contains($published, '$') || str_contains($host, '$') || PortMapping::isLoopbackHost($host)) {
            return [];
        }
        if (preg_match('/^(\d+)(?:-(\d+))?$/', $published, $m) !== 1) {
            return [];
        }
        $from = (int) $m[1];
        $to = isset($m[2]) ? (int) $m[2] : $from;
        if ($from < 1 || $to < $from || $to - $from > self::MAX_RANGE) {
            return [];
        }

        return [[
            'from' => $from,
            'to' => $to,
            'host' => in_array($host, ['0.0.0.0', '::'], true) ? '' : $host,
            'protocol' => strtolower(trim($protocol)) ?: 'tcp',
        ]];
    }
}
