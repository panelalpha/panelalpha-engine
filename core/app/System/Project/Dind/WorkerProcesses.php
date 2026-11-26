<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Workload\WorkerState;
use App\System\Project\Dind as DindProject;

/**
 * The worker services' containers as Docker has them, and what they printed last.
 *
 * @psalm-import-type WorkerRow from WorkerState
 */
class WorkerProcesses
{
    private const TIMEOUT_SECONDS = 30;

    public const LOG_LINES = 20;

    public function __construct(private readonly DindProject $project) {}

    /**
     * @param  list<string>  $services
     * @return ?list<WorkerRow> null when the account's daemon could not be asked
     */
    public function rows(array $services): ?array
    {
        try {
            $daemon = $this->project->accountDaemon();
            $inspected = $daemon->containers($daemon->stackContainerIds(true, false, timeout: self::TIMEOUT_SECONDS), self::TIMEOUT_SECONDS);
        } catch (\Throwable) {
            return null;
        }

        return WorkerState::rows($inspected, $services);
    }

    /**
     * Each container's last lines, both streams, oldest first; a container that could not be read prints nothing.
     *
     * @param  list<WorkerRow>  $rows
     * @return array<string, list<string>> container name => its lines
     */
    public function lastLines(array $rows, int $lines = self::LOG_LINES): array
    {
        $printed = [];
        foreach ($rows as $row) {
            $printed[$row['container']] = $this->tail($row['container'], $lines);
        }

        return $printed;
    }

    /** @return list<string> */
    private function tail(string $container, int $lines): array
    {
        try {
            $out = $this->project->accountDaemon()->logTail($container, $lines, self::TIMEOUT_SECONDS);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_filter(preg_split('/\R/', rtrim($out)) ?: [], static fn (string $line): bool => trim($line) !== ''));
    }
}
