<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Health\CheckResult;
use App\Lib\Deploy\Health\CheckRunner;
use App\Lib\Deploy\Health\HealthCheck;
use App\Lib\Deploy\Workload\WorkerState;
use App\Lib\Deploy\Workload\Workload;
use App\Models\Domain;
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

    /** Seconds between asks of a name that still answers: the reload the withdraw issued may not have taken effect. */
    public const RECHECK_DELAYS = [1, 2, 4];

    /**
     * @param  (\Closure(string): array{code: int, default404: bool})|null  $edge  what the webserver answers for a name over http
     * @param  (\Closure(int): void)|null  $sleep
     */
    public function __construct(
        private readonly WorkerProcesses $processes,
        private readonly ?\Closure $edge = null,
        private readonly ?\Closure $sleep = null,
    ) {}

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

        $domain = $workers['check'] === null ? (self::domainCheck($user) ?? $this->routedNameCheck($user)) : null;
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
     * The name a worker gave up, still routed to it: its domain record went, but the webserver answers the name with
     * something other than its own 404, so visitors get an error page while nothing in the record says so. A name
     * another project has taken since is that project's.
     *
     * @return ?array<string, mixed>
     */
    private function routedNameCheck(User $user): ?array
    {
        $name = trim((string) $user->domain);
        if ($this->edge === null || ! $user->exists || $name === '' || Domain::domainOrAliasExists($name)) {
            return null;
        }
        $code = $this->answerCode($name);
        foreach (self::RECHECK_DELAYS as $delay) {
            if ($code === null) {
                return null;
            }
            ($this->sleep ?? static fn (int $seconds) => sleep($seconds))($delay);
            $code = $this->answerCode($name);
        }
        if ($code === null) {
            return null;
        }

        return [
            'id' => self::CHECK_HAS_DOMAIN,
            'group' => 'runtime',
            'status' => CheckResult::STATUS_FAIL,
            'severity' => HealthCheck::SEVERITY_ERROR,
            'title' => 'The project runs as a worker, and its domain still points at it.',
            'detail' => "{$name} still answers HTTP {$code}: the webserver kept its route to the project, and a worker answers no HTTP, so visitors get an error page.",
            'fix' => 'Set the project\'s workload back to web to serve the site, or deploy it again as a worker, which removes the route.',
            'evidence' => ['domain' => $name, 'http_code' => $code],
        ];
    }

    /** The status the webserver answers for the name, or null when it does not route it or could not be asked. */
    private function answerCode(string $name): ?int
    {
        try {
            $answer = ($this->edge)($name);
        } catch (\Throwable) {
            return null;
        }

        return $answer['code'] === 0 || $answer['default404'] ? null : $answer['code'];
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
