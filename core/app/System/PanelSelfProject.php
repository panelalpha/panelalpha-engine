<?php

namespace App\System;

use App\Models\User;
use App\System;
use App\System\Project\Dind\Paths;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The engine-hosted PanelAlpha panel: the system project whose compose runs a published panel image, and which
 * image that is. The installer deploys it as a one-service compose (`panel`) under ~/project.
 */
class PanelSelfProject
{
    public const SERVICE = 'panel';

    public function __construct(private readonly System $system) {}

    /**
     * The panel's project: the caller's own when it is a system project running a panel image, else the one system
     * project that runs one. Null when there is none, or more than one to choose from.
     */
    public function find(?string $callersProject): ?string
    {
        if ($callersProject !== null && $this->isSystem($callersProject) && $this->runsPanelImage($callersProject)) {
            return $callersProject;
        }

        $panels = array_values(array_filter($this->systemProjects(), $this->runsPanelImage(...)));

        return count($panels) === 1 ? $panels[0] : null;
    }

    /** The image the project's compose runs for the panel service, or null when it cannot be read. */
    public function image(string $username): ?string
    {
        $yaml = $this->compose($username);
        if ($yaml === null) {
            return null;
        }
        try {
            $compose = Yaml::parse($yaml);
        } catch (ParseException) {
            return null;
        }
        $services = is_array($compose) && is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $service = $services[self::SERVICE] ?? (count($services) === 1 ? reset($services) : null);
        $image = is_array($service) ? ($service['image'] ?? null) : null;

        return is_string($image) && $image !== '' ? $image : null;
    }

    private function runsPanelImage(string $username): bool
    {
        $image = $this->image($username);

        return $image !== null && PanelEditionImage::edition($image) !== null;
    }

    /** @return list<string> */
    protected function systemProjects(): array
    {
        return User::systemUsernames();
    }

    protected function isSystem(string $username): bool
    {
        return User::findByUsername($username)?->isSystem() === true;
    }

    /** The compose file the project brought, the way compose itself would pick it. */
    protected function compose(string $username): ?string
    {
        $dir = $this->system->projectHomeDirPath($username).'/project';
        foreach (Paths::composeFileCandidates() as $name) {
            $yaml = $this->system->filesystem()->cat("{$dir}/{$name}");
            if ($yaml !== null) {
                return $yaml;
            }
        }

        return null;
    }
}
