<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\Sidecar\ServiceRole;

/**
 * The `tty` / `stdin_open` a repository's own compose gives the service that runs its Dockerfile:
 * a CMD ending in `exec bash` (MintHCM) reads EOF without a terminal, exits 0 and restart-loops.
 */
final class RepositoryAppTerminal
{
    private const KEYS = ['tty', 'stdin_open'];

    /**
     * @param  array<string, ?string>  $composeFiles  path relative to the project
     *                                                root => its contents (null when absent), in the order to consult
     * @return array<string, true> the keys of {@see KEYS} the app service sets
     */
    public static function settings(string $dockerfile, array $composeFiles, ?string $projectIdentity = null): array
    {
        $dockerfile = RepositoryImageService::normalise($dockerfile);
        foreach ($composeFiles as $path => $raw) {
            $services = RepositoryImageService::servicesIn($raw);
            if ($services === []) {
                continue;
            }
            $service = (RepositoryImageService::buildingService($services, dirname((string) $path), $dockerfile)[1] ?? null)
                ?? self::applicationService($services, $projectIdentity);
            if ($service !== null) {
                return self::terminalOf($service);
            }
        }

        return [];
    }

    /**
     * The one service the file runs as its application (MintHCM's
     * `minthcm-web` runs the published image of the Dockerfile we build).
     *
     * @param  array<string, mixed>  $services
     * @return array<string, mixed>|null
     */
    private static function applicationService(array $services, ?string $projectIdentity): ?array
    {
        $found = [];
        foreach ($services as $name => $service) {
            if (is_array($service) && ServiceRole::isApplication((string) $name, $service, $services, $projectIdentity)) {
                $found[] = $service;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, true>
     */
    private static function terminalOf(array $service): array
    {
        $settings = [];
        foreach (self::KEYS as $key) {
            $value = $service[$key] ?? null;
            if ($value === true || (is_string($value) && strtolower(trim($value)) === 'true')) {
                $settings[$key] = true;
            }
        }

        return $settings;
    }
}
