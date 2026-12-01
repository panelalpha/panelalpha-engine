<?php

namespace App\System\Project\Backup;

use App\System\Privileged;
use App\System\Project as UserProject;

/** The per-backup scratch directory in the core container that items are written to and read from. */
final class StagingDirectory
{
    private const string ROOT = '/var/tmp/panelalpha-backup';

    private const string OWNER = 'www-data';

    private const int WRITABLE_BY_OTHERS = 0022;

    private static ?string $root = null;

    public function __construct(
        private UserProject $project,
    ) {}

    /** Test seam: one staging root per test worker, null restores the shipped one. */
    public static function rootAt(?string $root): void
    {
        self::$root = $root;
    }

    public static function root(): string
    {
        return self::$root ?? self::ROOT;
    }

    /** $backupId names the run: a backup's id, or another job's own label. */
    public function path(string $username, int|string $backupId): string
    {
        return self::root().'/'.$username.'/'.$backupId.'/';
    }

    public function ensure(string $path): void
    {
        $normalized = $this->assertInsideRoot($path);
        if (! is_dir($normalized) && ! is_link($normalized)) {
            $this->create($path, $normalized);
        }

        $this->assertTrusted($normalized);
    }

    public function clean(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }

        if ($this->removedWithoutRoot($path, $entries)) {
            return;
        }
        $normalized = $this->assertInsideRoot($path);
        $this->project->system()->exec(Privileged::files()->removeTree($normalized));
        $this->removeParentIfEmpty($path);
    }

    /**
     * The @ keeps Laravel from promoting "mkdir(): Permission denied" to an ErrorException when the
     * queue worker runs as www-data and the bind-mount is still root-owned; the root broker then creates it.
     */
    private function create(string $path, string $normalized): void
    {
        if (@mkdir($normalized, 0700, true) || is_dir($normalized)) {
            return;
        }

        $this->project->system()->exec(Privileged::files()->makeDirectories($normalized));
        $this->project->system()->exec(Privileged::files()->changeOwnerRecursively(self::OWNER.':'.self::OWNER, $normalized));

        if (! is_dir($normalized)) {
            throw new \RuntimeException('Failed to create staging directory: '.$path);
        }
    }

    /** Root extracts what is staged here, so every directory below the root must be the engine's alone. */
    private function assertTrusted(string $normalized): void
    {
        clearstatcache();
        foreach ($this->directoriesBelowRoot($normalized) as $directory) {
            if (! $this->isTheEnginesAlone($directory)) {
                throw new \RuntimeException('Refusing staging directory '.$directory.': it is not owned by the engine alone');
            }
        }
    }

    private function isTheEnginesAlone(string $directory): bool
    {
        $stat = is_link($directory) ? false : @lstat($directory);

        return $stat !== false
            && in_array($stat['uid'], $this->trustedOwners(), true)
            && ($stat['mode'] & self::WRITABLE_BY_OTHERS) === 0;
    }

    /** @return list<string> */
    private function directoriesBelowRoot(string $normalized): array
    {
        $directories = [];
        $directory = self::root();
        foreach (explode('/', substr($normalized, strlen(self::root()) + 1)) as $component) {
            $directory .= '/'.$component;
            $directories[] = $directory;
        }

        return $directories;
    }

    /** @return list<int> */
    private function trustedOwners(): array
    {
        $owners = [0];
        if (function_exists('posix_geteuid')) {
            $owners[] = posix_geteuid();
        }
        $entry = function_exists('posix_getpwnam') ? posix_getpwnam(self::OWNER) : false;
        if (is_array($entry)) {
            $owners[] = (int) $entry['uid'];
        }

        return $owners;
    }

    /**
     * @param  list<string>  $entries
     */
    private function removedWithoutRoot(string $path, array $entries): bool
    {
        $this->unlinkFiles($path, $entries);
        @rmdir($path);
        $this->removeParentIfEmpty($path);

        return ! is_dir($path);
    }

    /**
     * @param  list<string>  $entries
     */
    private function unlinkFiles(string $dir, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = $dir.$entry;
            if (is_file($fullPath)) {
                @unlink($fullPath);
            }
        }
    }

    /** The per-account directory above a staging dir, never the staging root itself. */
    private function removeParentIfEmpty(string $path): void
    {
        $parent = dirname(rtrim($path, '/'));
        if ($parent !== self::root() && is_dir($parent) && $this->isEmptyDirectory($parent)) {
            @rmdir($parent);
        }
    }

    private function assertInsideRoot(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');
        $root = self::root();
        if ($normalized === $root || ! str_starts_with($normalized, $root.'/')) {
            throw new \RuntimeException('Invalid staging path: '.$path);
        }
        if (str_contains($normalized, '..')) {
            throw new \RuntimeException('Invalid staging path: '.$path);
        }

        return $normalized;
    }

    private function isEmptyDirectory(string $path): bool
    {
        $entries = scandir($path);

        return $entries !== false && count($entries) === 2;
    }
}
