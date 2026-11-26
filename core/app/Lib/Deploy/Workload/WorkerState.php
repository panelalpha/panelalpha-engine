<?php

namespace App\Lib\Deploy\Workload;

use App\Lib\Deploy\Health\CheckResult;
use App\Lib\Deploy\Health\HealthCheck;
use App\System\Project\Dind\AppHealth;

/**
 * A worker judged by its process, from `docker inspect` of its containers: running and not restarting is healthy;
 * restarting, a restart count that grew, or a process that exited (code 0 included) is not.
 *
 * @psalm-type WorkerRow = array{service: string, container: string, state: string, exit_code: int, restarts: int, started_at: ?string}
 */
final class WorkerState
{
    public const CHECK_RESTARTING = 'worker-restarting';

    public const CHECK_EXITED = 'worker-exited';

    public const CHECK_NO_CONTAINER = 'worker-no-container';

    public const SERVING_RESTARTING = 'worker-restarting';

    public const SERVING_EXITED = 'worker-exited';

    private const RUNNING = 'running';

    private const RESTARTING = 'restarting';

    private const DOCKER_UNSET_TIME = '0001-01-01T00:00:00Z';

    /**
     * One row per container of a worker service, named by its compose service.
     *
     * @param  list<array<string, mixed>|null>  $inspected
     * @param  list<string>  $services
     * @return list<WorkerRow>
     */
    public static function rows(array $inspected, array $services): array
    {
        $rows = [];
        foreach ($inspected as $container) {
            $service = is_array($container) ? ($container['Config']['Labels']['com.docker.compose.service'] ?? null) : null;
            if (! is_string($service) || ! in_array($service, $services, true)) {
                continue;
            }
            $state = is_array($container['State'] ?? null) ? $container['State'] : [];
            $rows[] = [
                'service' => $service,
                'container' => ltrim((string) ($container['Name'] ?? ''), '/'),
                'state' => strtolower((string) ($state['Status'] ?? '')),
                'exit_code' => (int) ($state['ExitCode'] ?? 0),
                'restarts' => (int) ($container['RestartCount'] ?? 0),
                'started_at' => self::startedAt($state['StartedAt'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * Why the workers are not running as a worker must, worst first; null while every one runs and none restarted since
     * $before. A service with no container counts too: compose created nothing for it.
     *
     * @param  list<string>  $services
     * @param  ?list<WorkerRow>  $before
     * @param  list<WorkerRow>  $after
     */
    public static function failure(array $services, ?array $before, array $after): ?string
    {
        $check = self::check($services, $before, $after);

        return $check === null ? null : (string) $check['detail'];
    }

    /**
     * The failed check, as {@see AppHealth} records its own; null when every worker runs.
     *
     * @param  list<string>  $services
     * @param  ?list<WorkerRow>  $before
     * @param  list<WorkerRow>  $after
     * @return ?array<string, mixed>
     */
    public static function check(array $services, ?array $before, array $after): ?array
    {
        $missing = array_values(array_diff($services, array_column($after, 'service')));
        $exited = [];
        $restarting = [];
        foreach ($after as $row) {
            if ($row['state'] === self::RESTARTING || self::restartedSince($row, $before)) {
                $restarting[] = self::described($row);
            } elseif ($row['state'] !== self::RUNNING) {
                $exited[] = self::described($row);
            }
        }

        return match (true) {
            $exited !== [] => self::failed(self::CHECK_EXITED, 'The worker is not running.', $exited, 'A worker is meant to run until it is stopped: one that exits, code 0 included, is a failure. A one-shot job belongs in cron or an install/upgrade command.'),
            $restarting !== [] => self::failed(self::CHECK_RESTARTING, 'The worker keeps restarting.', $restarting, 'Read its output: the reason it exits is there.'),
            $missing !== [] => self::failed(self::CHECK_NO_CONTAINER, 'The worker has no container.', array_map(static fn (string $service): string => "{$service} has no container", $missing), 'Deploy the project again, or start it.'),
            default => null,
        };
    }

    /** The serving word a worker verdict is recorded with: `ok`, or what is wrong. */
    public static function serving(?array $check): string
    {
        return match ($check['id'] ?? null) {
            null => 'ok',
            self::CHECK_RESTARTING => self::SERVING_RESTARTING,
            default => self::SERVING_EXITED,
        };
    }

    /**
     * What the project info shows of each worker: its state, restarts and how long it has run, at $now.
     *
     * @param  list<WorkerRow>  $rows
     * @return list<array{service: string, container: string, state: string, exit_code: ?int, restarts: int, started_at: ?string, uptime_seconds: ?int}>
     */
    public static function view(array $rows, int $now): array
    {
        return array_map(static function (array $row) use ($now): array {
            $started = $row['started_at'] === null ? false : strtotime($row['started_at']);
            $running = $row['state'] === self::RUNNING;

            return [
                'service' => $row['service'],
                'container' => $row['container'],
                'state' => $row['state'],
                'exit_code' => $running ? null : $row['exit_code'],
                'restarts' => $row['restarts'],
                'started_at' => $row['started_at'],
                'uptime_seconds' => $running && $started !== false ? max(0, $now - $started) : null,
            ];
        }, $rows);
    }

    /** @param  ?list<WorkerRow>  $before */
    private static function restartedSince(array $row, ?array $before): bool
    {
        foreach ($before ?? [] as $earlier) {
            if ($earlier['container'] === $row['container']) {
                return $row['restarts'] > $earlier['restarts'];
            }
        }

        return false;
    }

    /** @param  WorkerRow  $row */
    private static function described(array $row): string
    {
        $times = $row['restarts'] === 1 ? 'time' : 'times';
        $what = match ($row['state']) {
            self::RUNNING => 'running again',
            self::RESTARTING => "restarting, last exit code {$row['exit_code']}",
            '' => 'gone',
            default => "{$row['state']} with code {$row['exit_code']}",
        };

        return "{$row['service']} ({$what}, restarted {$row['restarts']} {$times})";
    }

    /**
     * @param  list<string>  $evidence
     * @return array<string, mixed>
     */
    private static function failed(string $id, string $title, array $evidence, string $fix): array
    {
        return [
            'id' => $id,
            'group' => 'runtime',
            'status' => CheckResult::STATUS_FAIL,
            'severity' => HealthCheck::SEVERITY_ERROR,
            'title' => $title,
            'detail' => 'Docker reports '.implode(', ', $evidence).'.',
            'fix' => $fix,
            'evidence' => ['workers' => $evidence],
        ];
    }

    /** Docker's nanoseconds dropped, so every reader parses it. */
    private static function startedAt(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || $value === self::DOCKER_UNSET_TIME) {
            return null;
        }
        $time = strtotime((string) preg_replace('/\.\d+/', '', $value));

        return $time === false ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
