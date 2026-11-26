<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Workload\WorkerState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

/**
 * A worker answers nothing, so its deploy is judged by its process: it must stay running, with no restart, for the
 * settle window. On Laravel's clock and sleep, so a test runs the window without waiting it out.
 */
class WorkerSettle
{
    public const NOT_RUNNING = 'The worker did not stay running: ';

    private const POLL_SECONDS = 2;

    public function __construct(private readonly WorkerProcesses $processes) {}

    public static function seconds(): int
    {
        return max(0, (int) config('deploy.worker_settle_seconds', 30));
    }

    /**
     * Null once each of $services stayed up through the window, else why not: what Docker reports, then what it printed.
     *
     * @param  list<string>  $services
     */
    public function failure(array $services, ?DeployLogger $logger): ?string
    {
        $seconds = self::seconds();
        $logger?->info("Checking that the worker stays running for {$seconds} s: ".implode(', ', $services));
        $before = $this->processes->rows($services);
        $deadline = Carbon::now()->getTimestamp() + $seconds;
        while (true) {
            $logger?->throwIfCancelled();
            $rows = $this->processes->rows($services) ?? [];
            $failure = WorkerState::failure($services, $before, $rows);
            if ($failure !== null) {
                return $this->withOutput($failure, $rows, $logger);
            }
            if (Carbon::now()->getTimestamp() >= $deadline) {
                $logger?->ok("The worker stayed running for {$seconds} s");

                return null;
            }
            Sleep::sleep(self::POLL_SECONDS);
        }
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function withOutput(string $failure, array $rows, ?DeployLogger $logger): string
    {
        $logger?->warn(self::NOT_RUNNING.$failure);
        $printed = [];
        foreach ($this->processes->lastLines($rows) as $container => $lines) {
            foreach ($lines as $line) {
                $printed[] = count($rows) > 1 ? "{$container}: {$line}" : $line;
            }
        }
        if ($printed === []) {
            return self::NOT_RUNNING.$failure;
        }
        $logger?->info('What the worker printed last:');
        foreach ($printed as $line) {
            $logger?->info($line);
        }

        return self::NOT_RUNNING.$failure."\nWhat it printed last:\n".implode("\n", $printed);
    }

    /** The line of a deploy's output that says why its worker did not stay running; null when there is none. */
    public static function verdictIn(string $output): ?string
    {
        return preg_match('/^'.preg_quote(self::NOT_RUNNING, '/').'.*$/m', $output, $match) === 1 ? $match[0] : null;
    }
}
