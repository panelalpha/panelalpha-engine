<?php

namespace App\System\Project\Dind;

use App\System\Privileged;
use App\System\Project\ContainerLimits;
use App\System\Project\Dind;
use App\System\Project\PhpHosting;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Puts a project's memory limit in its account's compose file and on the running container, nothing else:
 * re-rendering the template would move an older account onto today's image and mounts. A PHP hosting account is
 * one container too (its `php` service), capped the same way; its process cap follows the limit
 * ({@see ContainerLimits::pidsLimit()}).
 */
final class AccountMemory
{
    public function __construct(private readonly Dind|PhpHosting $project) {}

    /**
     * Swap equals memory on the running container, as the template sets it: no swap at all. A limit Docker refuses
     * puts the compose file and the stored limit back to what the container runs with: left at the refused one, they
     * would fail every later start of the account.
     */
    public function apply(): void
    {
        $mb = $this->project->userModel()->effectiveMemoryLimit();
        $filesystem = $this->project->system()->filesystem();
        $path = $this->project->composeFilePath();
        $before = $filesystem->fileGetContents($path);

        [$compose, $container] = self::withLimit($before, $mb, $this->service());
        $filesystem->filePutContents($path, $compose);

        if (! $this->project->isRunning()) {
            return;
        }
        try {
            $this->project->system()->exec(Privileged::docker()->limitMemory($container ?? $this->project->userModel()->username, $mb));
        } catch (\Throwable $e) {
            $filesystem->filePutContents($path, $before);
            $this->restoreStoredLimit($before);

            throw $e;
        }
    }

    private function restoreStoredLimit(string $composeYaml): void
    {
        $compose = Yaml::parse($composeYaml);
        $limit = is_array($compose) ? ($compose['services'][$this->service()]['mem_limit'] ?? null) : null;
        if (! is_string($limit) || preg_match('/^(\d+)M$/', $limit, $mb) !== 1) {
            return;
        }

        $user = $this->project->userModel();
        $user->setDetails(['memory_limit' => (int) $mb[1]]);
        if ($user->exists) {
            $user->save();
        }
    }

    /**
     * The compose file with the account capped at $mb, and its container name.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function withLimit(string $composeYaml, int $mb, string $service = 'dind'): array
    {
        $compose = Yaml::parse($composeYaml);
        if (! is_array($compose) || ! is_array($compose['services'][$service] ?? null)) {
            throw new RuntimeException("No '{$service}' service in the account's compose file.");
        }
        $compose['services'][$service]['mem_limit'] = $mb.'M';
        $compose['services'][$service]['memswap_limit'] = $mb.'M';
        if ($service === 'php') {
            // Docker takes it when the container is next created; the running one keeps the cap it started with.
            $compose['services'][$service]['pids_limit'] = ContainerLimits::pidsLimit($mb);
        }

        $name = $compose['services'][$service]['container_name'] ?? null;

        return [Yaml::dump($compose, 8, 2), is_string($name) && $name !== '' ? $name : null];
    }

    /** The account container's compose service. */
    private function service(): string
    {
        return $this->project instanceof PhpHosting ? 'php' : 'dind';
    }
}
