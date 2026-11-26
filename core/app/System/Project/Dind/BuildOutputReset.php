<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Platform\Serve\ServeResolver;
use App\System;
use App\System\Privileged;

/**
 * Before a host build, which runs as the account: the checkout handed back to it, since the app's container runs as root
 * and writes into the mounted tree, then the output folders {@see ServeResolver::outputFolders()} names removed, their
 * build caches kept, so whatever the build leaves there it wrote.
 */
final class BuildOutputReset
{
    private const TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly System $system,
        private readonly ?DeployLogger $logger,
    ) {}

    public function handBack(string $projectDir, int $uid, int $gid): void
    {
        try {
            $this->system->exec(Privileged::files()->handTreeToAccount($projectDir, $uid, $gid, false), [], self::TIMEOUT_SECONDS);
        } catch (\Exception $e) {
            $this->logger?->warn('Could not give the project\'s files back to the account before building: '.$e->getMessage());
        }
    }

    /** @param  array<string, list<string>>  $folders  relative to $appDir, each with the entries it keeps */
    public function removeOutput(string $appDir, array $folders): void
    {
        $removed = [];
        $paths = [];
        foreach ($folders as $folder => $kept) {
            $found = $this->removablePaths($appDir, (string) $folder, $kept);
            if ($found !== null) {
                $removed[] = $kept === [] ? "{$folder}/" : "{$folder}/ but its ".implode(', ', $kept);
                array_push($paths, ...$found);
            }
        }
        if ($paths !== []) {
            $this->remove($paths, $removed);
        }
    }

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $removed
     */
    private function remove(array $paths, array $removed): void
    {
        try {
            $this->system->exec(Privileged::files()->removeTree(...$paths), [], self::TIMEOUT_SECONDS);
            $this->logger?->info('Removed the last build\'s output before building: '.implode(', ', $removed));
        } catch (\Exception $e) {
            $this->logger?->warn('Could not remove the last build\'s output before building: '.$e->getMessage());
        }
    }

    /**
     * $folder's entries but $kept, or the folder itself when it keeps none; null when it is no real directory of its own
     * inside $appDir, which a link on the way would make it.
     *
     * @param  list<string>  $kept
     * @return ?list<string>
     */
    private function removablePaths(string $appDir, string $folder, array $kept): ?array
    {
        $folder = trim($folder, '/');
        $path = rtrim($appDir, '/').'/'.$folder;
        if (! self::isOwnDirectory($appDir, $folder, $path)) {
            return null;
        }
        if ($kept === []) {
            return [$path];
        }
        $entries = array_values(array_diff(scandir($path) ?: [], ['.', '..', ...$kept]));

        return $entries === [] ? null : array_map(static fn (string $entry): string => $path.'/'.$entry, $entries);
    }

    private static function isOwnDirectory(string $appDir, string $folder, string $path): bool
    {
        if ($folder === '' || $folder === '.' || in_array('..', explode('/', $folder), true)) {
            return false;
        }
        clearstatcache(true);
        $root = realpath($appDir);

        return $root !== false && is_dir($path) && realpath($path) === $root.'/'.$folder;
    }
}
