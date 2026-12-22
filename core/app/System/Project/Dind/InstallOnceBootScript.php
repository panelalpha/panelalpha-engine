<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Compose\ComposeValues;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Platform\ManifestPath;
use App\Lib\Deploy\Platform\PlatformStage;
use App\Lib\Deploy\Platform\StageScript;
use App\System\Project\Dind as DindProject;

/**
 * The boot script of a project whose only deploy was made by an engine that installed again on every restart: it is
 * told in place to upgrade, since its container, not restarted here, keeps the environment that says install.
 */
final class InstallOnceBootScript
{
    private const MOUNT_TARGET = '/app';

    /** Where the generated Dockerfile puts the script. */
    private const BAKED_PATH = '/'.StageScript::FILENAME;

    private const PHASE_LINE = 'PA_PHASE="${'.PlatformStage::PHASE_ENV.':-'.PlatformStage::UPGRADE.'}"';

    private const UPGRADE_LINE = 'PA_PHASE="'.PlatformStage::UPGRADE.'"';

    /** An image without a shell, or without the script, has no generated boot script to correct. */
    private const CORRECT_BAKED = 'if [ -f "$1" ]; then sed -i "s/^PA_PHASE=.*/$2/" "$1"; fi';

    /** What a container without a shell answers. */
    private const NO_SHELL = [126, 127];

    public function __construct(private readonly DindProject $project) {}

    /** Whether the project's containers were created by a first deploy, and its install finished. */
    public function isNeeded(): bool
    {
        return $this->saysInstall() && (new InstallProgress($this->project))->finished() !== false;
    }

    private function saysInstall(): bool
    {
        return ($this->appService()['environment'][PlatformStage::PHASE_ENV] ?? null) === PlatformStage::INSTALL;
    }

    /**
     * Whether every start now upgrades; false when the script is in the image of an app that does not run.
     *
     * @throws \RuntimeException when a running container's script could not be written
     */
    public function correct(): bool
    {
        $mounted = $this->mountedScript();
        if ($mounted !== null) {
            $this->correctMounted($mounted);

            return true;
        }

        return $this->correctBaked();
    }

    private function correctMounted(string $path): void
    {
        $filesystem = $this->project->system()->filesystem();
        if (! $filesystem->fileExists($path)) {
            return;
        }
        $filesystem->assertNotSymlink($path);
        $script = $filesystem->fileGetContents($path);
        $corrected = str_replace(self::PHASE_LINE, self::UPGRADE_LINE, $script);
        if ($corrected !== $script) {
            $filesystem->writeFileReplacingPath($path, $corrected, $this->project->userModel()->getChownString(), '755');
        }
    }

    private function correctBaked(): bool
    {
        $daemon = $this->project->accountDaemon();
        if (! $daemon->answers()) {
            return false;
        }
        if ($daemon->stackContainerIds(stopped: true, service: GeneratedCompose::APP_SERVICE) === []) {
            $this->project->composeWriter()->finishInstall();

            return true;
        }
        $containers = $daemon->stackContainerIds(service: GeneratedCompose::APP_SERVICE);
        foreach ($containers as $container) {
            $result = $daemon->exec($container, ['sh', '-c', self::CORRECT_BAKED, 'sh', self::BAKED_PATH, self::UPGRADE_LINE], 'root');
            if ($result['exit_code'] !== 0 && ! in_array($result['exit_code'], self::NO_SHELL, true)) {
                throw new \RuntimeException('its boot script could not be corrected: '.trim($result['stderr'].' '.$result['stdout']));
            }
        }

        return $containers !== [];
    }

    /** The script on the host, for an app that runs from its checkout; null for one that runs from its image. */
    private function mountedScript(): ?string
    {
        foreach (ComposeValues::stringList($this->appService()['volumes'] ?? null) as $mount) {
            [$source, $target] = explode(':', $mount) + [1 => ''];
            if (rtrim($target, '/') === self::MOUNT_TARGET && str_starts_with($source, '.')) {
                $directory = ManifestPath::resolve($this->project->userAppDirPath(), $source);

                return $directory === null ? null : $directory.'/'.StageScript::FILENAME;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function appService(): array
    {
        $path = $this->project->userAppComposeFilePath();
        $filesystem = $this->project->system()->filesystem();
        $compose = $filesystem->fileExists($path) ? ComposeYaml::parse((string) $filesystem->fileGetContents($path)) : null;
        $service = $compose['services'][GeneratedCompose::APP_SERVICE] ?? null;

        return is_array($service) ? $service : [];
    }
}
