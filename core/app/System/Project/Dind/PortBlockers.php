<?php

namespace App\System\Project\Dind;

use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Generation\NextGeneration;
use Illuminate\Support\Facades\Log;

/**
 * The containers of the account's compose project that still hold a host port
 * the new version publishes, and that made its start fail with "Bind for
 * 0.0.0.0:<port> failed: port is already allocated".
 *
 * The port cannot be chosen freely: the site's proxy rules, its health checks
 * and the port detection all name it, and every account has a Docker of its own
 * where the same port is meant to be free. What fails instead is a container
 * the engine left running: one of a service the run file dropped, the second
 * copy of a redeploy that never went away (project `<name>-next`), or one a
 * person started by hand. Docker counts it as publishing the port, so every
 * retry fails the same way. The project's own ones are removed here and the
 * start is tried once more. A stopped container holds no port at all.
 *
 * A container this project does not own is never removed: an account may hold
 * one a person started by hand, and {@see holderOf()} names it in the failure
 * instead.
 */
final class PortBlockers
{
    private const TIMEOUT_SECONDS = 30;

    /** One line per container that publishes a port: id, name, state, service, compose project. */
    private const PS_FORMAT = '{{.ID}}'."\t".'{{.Names}}'."\t".'{{.State}}'."\t"
        .'{{.Label "com.docker.compose.service"}}'."\t".'{{.Label "com.docker.compose.project"}}';

    public function __construct(
        private readonly DindProject $project,
    ) {}

    /**
     * Removes the containers of this project that still hold $port, and says which.
     *
     * @return list<string> one sentence per container removed, for the deploy log
     */
    public function free(int $port): array
    {
        $projectName = $this->projectName();
        if ($projectName === null) {
            return [];
        }

        $removed = [];
        foreach ($this->publishersOf($port) as $holder) {
            if (! $this->owns($holder['project'], $projectName)) {
                continue;
            }
            try {
                $this->project->shell()->execAsUser(
                    ['docker', 'rm', '-f', $holder['id']],
                    [],
                    self::TIMEOUT_SECONDS
                );
            } catch (\Throwable $e) {
                Log::warning(
                    "Could not remove the container {$holder['name']} holding port {$port} of "
                   ."{$this->project->username()}: ".$e->getMessage()
                );

                continue;
            }
            $removed[] = "Removed the container {$holder['name']} ({$holder['state']}), which still held port {$port}";
        }

        return $removed;
    }

    /**
     * The container that publishes $port, whoever started it.
     *
     * @return ?array{name: string, service: string, project: string}
     */
    public function holderOf(int $port): ?array
    {
        $holder = $this->publishersOf($port)[0] ?? null;

        return $holder === null
            ? null
            : ['name' => $holder['name'], 'service' => $holder['service'], 'project' => $holder['project']];
    }

    /** The compose project's name, or null when compose cannot read the run file. */
    private function projectName(): ?string
    {
        try {
            $raw = $this->project->shell()->execAsUserQuiet(
                $this->project->userAppComposeCommand(['config', '--format', 'json']),
                [],
                self::TIMEOUT_SECONDS
            );
        } catch (\Throwable) {
            return null;
        }
        /** @var mixed $config */
        $config = json_decode($raw, true);
        $name = is_array($config) && is_string($config['name'] ?? null) ? trim($config['name']) : '';

        return $name === '' ? null : $name;
    }

    /** The second copy of a redeploy runs as its own compose project. */
    private function owns(string $project, string $own): bool
    {
        return $project === $own || $project === NextGeneration::projectNameFor($own);
    }

    /**
     * @return list<array{id: string, name: string, state: string, service: string, project: string}>
     */
    private function publishersOf(int $port): array
    {
        if ($port <= 0) {
            return [];
        }
        try {
            $out = $this->project->shell()->execAsUserQuiet([
                'docker',
                'ps',
                '--all',
                '--filter',
                'publish='.$port,
                '--format',
                self::PS_FORMAT,
            ], [], self::TIMEOUT_SECONDS);
        } catch (\Throwable) {
            return [];
        }

        $holders = [];
        foreach (preg_split('/\R/', trim($out, "\r\n ")) ?: [] as $line) {
            $fields = explode("\t", trim($line, "\r\n "));
            if (count($fields) < 5 || $fields[0] === '') {
                continue;
            }
            $holders[] = [
                'id' => $fields[0],
                'name' => $fields[1],
                'state' => strtolower($fields[2]),
                'service' => self::label($fields[3]),
                'project' => self::label($fields[4]),
            ];
        }

        return $holders;
    }

    /** Docker prints an unset label as nothing, which a tab keeps apart from the next field, or as `<none>`. */
    private static function label(string $value): string
    {
        return $value === '<none>' ? '' : $value;
    }
}
