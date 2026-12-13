<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Health\CheckResult;
use App\Lib\Deploy\Health\CheckRunner;
use App\Lib\Deploy\Health\HealthCheck;
use App\Lib\Deploy\Workload\WorkerState;
use App\Lib\Deploy\Workload\Workload;
use App\Models\User;

/**
 * A worker's health is its process: running and not restarting since the last look. What is recorded of each worker
 * is what the project info shows: state, restarts, uptime and the last lines it printed.
 */
class WorkerHealth
{
    public const DETAIL = 'health_workers';

    /** A worker that still has a main domain: the domain answers visitors with an error page. */
    public const CHECK_HAS_DOMAIN = 'worker-has-domain';

    private const LOG_LINES = 10;

    public function __construct(private readonly WorkerProcesses $processes) {}

    /**
     * The report of a worker project, in {@see AppHealth::check()}'s shape: no ports, and `workers` beside the checks.
     *
     * @return array<string, mixed>
     */
    public function report(User $user): array
    {
        $workers = $this->observed($user);
        if ($workers === null) {
            return ['healthy' => false, 'ports' => [], 'error' => 'could not ask Docker about the worker\'s containers'];
        }

        $domain = $workers['check'] === null ? self::domainCheck($user) : null;
        if ($domain !== null) {
            return [
                'healthy' => false,
                'serving' => CheckRunner::SERVING_UNKNOWN,
                'ports' => [],
                'checks' => [$domain],
                'workers' => $workers['view'],
            ];
        }

        return [
            'healthy' => $workers['check'] === null,
            'serving' => WorkerState::serving($workers['check']),
            'ports' => [],
            'checks' => $workers['check'] === null ? [] : [$workers['check']],
            'workers' => $workers['view'],
        ];
    }

    /**
     * A worker answers no HTTP and gives up its domain once it runs; one that still has it sends visitors to an error
     * page, which a running process alone would report as healthy.
     *
     * @return ?array<string, mixed>
     */
    private static function domainCheck(User $user): ?array
    {
        $domain = $user->exists ? $user->getMainDomain()?->domain : null;
        if (! is_string($domain) || $domain === '') {
            return null;
        }

        return [
            'id' => self::CHECK_HAS_DOMAIN,
            'group' => 'runtime',
            'status' => CheckResult::STATUS_FAIL,
            'severity' => HealthCheck::SEVERITY_ERROR,
            'title' => 'The project runs as a worker, and its domain still points at it.',
            'detail' => "{$domain} still sends visitors to the project, and a worker answers no HTTP, so they get an error page.",
            'fix' => 'Set the project\'s workload back to web to serve the site, or deploy it again as a worker, which removes the domain.',
            'evidence' => ['domain' => $domain],
        ];
    }

    /**
     * A web project's report with the worker services it marks judged beside it; unchanged when Docker could not be asked.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function withMarkedWorkers(array $report, User $user): array
    {
        $workers = $this->observed($user);
        if ($workers === null) {
            return $report;
        }
        if ($workers['check'] !== null) {
            $report['checks'] = [...(array) ($report['checks'] ?? []), $workers['check']];
        }

        return $report + ['workers' => $workers['view']];
    }

    /**
     * @return ?array{check: ?array<string, mixed>, view: list<array<string, mixed>>}
     */
    private function observed(User $user): ?array
    {
        $services = Workload::workerServices($user);
        $rows = $this->processes->rows($services);
        if ($rows === null) {
            return null;
        }
        $check = WorkerState::check($services, self::previous($user), $rows);
        $lines = $this->processes->lastLines($rows, self::LOG_LINES);
        $view = array_map(
            static fn (array $worker): array => $worker + ['log_tail' => $lines[$worker['container']] ?? []],
            WorkerState::view($rows, time())
        );

        return ['check' => $check, 'view' => $view];
    }

    /**
     * What the last look recorded, so a restart since counts even when Docker shows the worker running again.
     *
     * @return ?list<array{service: string, container: string, state: string, exit_code: int, restarts: int, started_at: ?string}>
     */
    private static function previous(User $user): ?array
    {
        $recorded = $user->getDetails()[self::DETAIL] ?? null;
        if (! is_array($recorded)) {
            return null;
        }
        $rows = [];
        foreach ($recorded as $worker) {
            if (is_array($worker) && is_string($worker['container'] ?? null) && is_int($worker['restarts'] ?? null)) {
                $rows[] = [
                    'service' => (string) ($worker['service'] ?? ''),
                    'container' => $worker['container'],
                    'state' => (string) ($worker['state'] ?? ''),
                    'exit_code' => (int) ($worker['exit_code'] ?? 0),
                    'restarts' => $worker['restarts'],
                    'started_at' => is_string($worker['started_at'] ?? null) ? $worker['started_at'] : null,
                ];
            }
        }

        return $rows;
    }
}
