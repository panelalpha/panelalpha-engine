<?php

namespace App\System\Project\Dind;

use App\System\AccountContainers;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Generation\NextGeneration;
use Illuminate\Support\Facades\Log;

/**
 * The containers of the account's compose project that still hold a host port the new version publishes, failing
 * its start with "port is already allocated": a service the run file dropped, a redeploy's leftover `<name>-next`
 * copy, the stack the project ran under its earlier compose project name before its compose file changed the
 * top-level `name:`, or one started by hand. The port itself is fixed (proxy rules, health checks and detection name
 * it), so the project's own holders are removed and the start is tried once more. A container this project does not
 * own is never removed; {@see holderOf()} names it in the failure instead.
 */
final class PortBlockers
{
    private const TIMEOUT_SECONDS = 30;

    /** One line per container that publishes a port: id, name, state, service, compose project, compose directory. */
    private const PS_FORMAT = '{{.ID}}'."\t".'{{.Names}}'."\t".'{{.State}}'."\t"
        .'{{.Label "com.docker.compose.service"}}'."\t".'{{.Label "com.docker.compose.project"}}'."\t"
        .'{{.Label "'.AccountContainers::WORKING_DIR_LABEL.'"}}';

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
            if (! $this->owns($holder, $projectName)) {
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
                $this->project->userAppCompose()->config(),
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

    /**
     * The second copy of a redeploy runs as its own compose project. So does the project's earlier stack once its
     * compose file changed the top-level `name:`: compose started it from the same checkout directory, under a
     * name the new run file no longer gives, so neither `--remove-orphans` nor `up` itself takes it down.
     *
     * @param  array{project: string, workingDir: string}  $holder
     */
    private function owns(array $holder, string $own): bool
    {
        if ($holder['project'] === $own || $holder['project'] === NextGeneration::projectNameFor($own)) {
            return true;
        }

        return $holder['project'] !== '' && $holder['workingDir'] !== ''
            && rtrim($holder['workingDir'], '/') === rtrim($this->project->userAppDirPath(), '/');
    }

    /**
     * @return list<array{id: string, name: string, state: string, service: string, project: string, workingDir: string}>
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
                'workingDir' => self::label($fields[5] ?? ''),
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
