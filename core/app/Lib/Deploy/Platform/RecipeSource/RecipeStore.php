<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\SourceRecipes;
use Throwable;

/**
 * The recipes this engine keeps beside the ones it ships, under core storage (`storage/recipes/`):
 *
 * - `local/<host>/<owner>/<repo>/`: the operator's own, which nothing here writes, prunes or replaces;
 * - `sets/<commit>/<host>/<owner>/<repo>/`: each downloaded set, by the commit it came from;
 * - `current`: a relative link to the set in use, switched with one rename, so a reader sees the old set or the new;
 * - `state.json`: what the last check found.
 *
 * Readers get the set's real path, never the link: the root broker refuses to walk through a link, and a path that
 * names the commit keys {@see SourceRecipes}'s cache to that set.
 */
final class RecipeStore
{
    public const LOCAL = 'local';

    public const SETS = 'sets';

    public const CURRENT = 'current';

    public const STATE = 'state.json';

    private const STAGING_PREFIX = '.staging-';

    private const COMMIT = '/^[0-9a-f]{40}([0-9a-f]{24})?$/';

    public function __construct(private readonly string $root) {}

    public static function fromConfig(): self
    {
        $root = config('deploy.recipes.store');

        return new self(rtrim(is_string($root) && $root !== '' ? $root : storage_path('recipes'), '/'));
    }

    /**
     * The trees that outrank the shipped one, most specific first: the operator's own, then the downloaded set
     * while downloading is on. Never throws: a store it cannot read leaves the shipped recipes alone in use.
     *
     * @return list<string>
     */
    public static function lookupRoots(): array
    {
        try {
            $store = self::fromConfig();
            $roots = [];
            $local = $store->localDirectory();
            if (is_dir($local)) {
                $roots[] = $local;
            }
            $active = $store->activeDirectory();
            if ($active !== null && (new RecipeSourceSettings)->enabled()) {
                $roots[] = $active;
            }

            return $roots;
        } catch (Throwable) {
            return [];
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    public function localDirectory(): string
    {
        return $this->root.'/'.self::LOCAL;
    }

    public function setDirectory(string $commit): string
    {
        return $this->root.'/'.self::SETS.'/'.$commit;
    }

    public function hasSet(string $commit): bool
    {
        return preg_match(self::COMMIT, $commit) === 1 && is_dir($this->setDirectory($commit));
    }

    /** The commit `current` names, when it names a set that is there. */
    public function activeCommit(): ?string
    {
        $link = $this->root.'/'.self::CURRENT;
        clearstatcache(true, $link);
        $target = @readlink($link);
        if (! is_string($target)) {
            return null;
        }
        $commit = basename($target);
        if ($target !== self::SETS.'/'.$commit || ! $this->hasSet($commit)) {
            return null;
        }

        return $commit;
    }

    /** The real directory of the set in use, null when none is. */
    public function activeDirectory(): ?string
    {
        $commit = $this->activeCommit();

        return $commit === null ? null : $this->setDirectory($commit);
    }

    /** A new empty directory beside the sets, so the finished one moves into place with a rename. */
    public function newStaging(): string
    {
        $sets = $this->root.'/'.self::SETS;
        $this->ensureDirectory($sets);
        $dir = $sets.'/'.self::STAGING_PREFIX.bin2hex(random_bytes(6));
        if (! @mkdir($dir, 0755)) {
            throw new \RuntimeException("Cannot create {$dir}.");
        }

        return $dir;
    }

    /** Moves a checked tree into place as the set of $commit and switches to it; one already there is reused. */
    public function install(string $staging, string $commit): void
    {
        if (preg_match(self::COMMIT, $commit) !== 1) {
            throw new \InvalidArgumentException("Not a commit: {$commit}");
        }
        if ($this->hasSet($commit)) {
            self::removeTree($staging);
        } elseif (! @rename($staging, $this->setDirectory($commit))) {
            throw new \RuntimeException('Cannot move the downloaded recipes into '.$this->setDirectory($commit).'.');
        }
        $this->activate($commit);
    }

    /**
     * Points `current` at $commit's set with one rename over the old link, so no reader finds it missing; the set it
     * named before is remembered as the one to keep.
     */
    public function activate(string $commit): void
    {
        if (! $this->hasSet($commit)) {
            throw new \RuntimeException("No recipe set for {$commit}.");
        }
        $before = $this->activeCommit();
        if ($before === $commit) {
            return;
        }
        $link = $this->root.'/'.self::CURRENT;
        $temporary = $link.'.'.bin2hex(random_bytes(6));
        if (! @symlink(self::SETS.'/'.$commit, $temporary) || ! @rename($temporary, $link)) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot switch {$link} to {$commit}.");
        }
        clearstatcache(true, $link);
        if ($before !== null) {
            $this->writeState(['previous_commit' => $before]);
        }
    }

    /** Takes the downloaded recipes out of use; the sets stay for when downloading is turned on again. */
    public function deactivate(): void
    {
        $link = $this->root.'/'.self::CURRENT;
        if (is_link($link)) {
            @unlink($link);
            clearstatcache(true, $link);
        }
    }

    /**
     * Removes every set but the one in use and the one before it, and any staging tree a killed run left. Run only
     * under {@see lock()}, as a staging tree of a live run would go too.
     *
     * @return list<string> the commits removed
     */
    public function prune(): array
    {
        $sets = $this->root.'/'.self::SETS;
        if (! is_dir($sets)) {
            return [];
        }
        $keep = array_filter([$this->activeCommit(), $this->state()['previous_commit'] ?? null], 'is_string');
        $removed = [];
        foreach (scandir($sets) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $keep, true)) {
                continue;
            }
            self::removeTree($sets.'/'.$entry);
            if (! str_starts_with($entry, self::STAGING_PREFIX)) {
                $removed[] = $entry;
            }
        }
        foreach (glob($this->root.'/'.self::CURRENT.'.*') ?: [] as $leftover) {
            if (is_link($leftover)) {
                @unlink($leftover);
            }
        }

        return $removed;
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $raw = @file_get_contents($this->root.'/'.self::STATE);
        $state = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($state) ? $state : [];
    }

    /** @param  array<string, mixed>  $changes  merged over what is stored */
    public function writeState(array $changes): void
    {
        $this->ensureDirectory($this->root);
        $path = $this->root.'/'.self::STATE;
        $temporary = $path.'.'.bin2hex(random_bytes(6));
        $json = json_encode([...$this->state(), ...$changes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($temporary, $json."\n") === false || ! @rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot write {$path}.");
        }
    }

    /** The next scheduled run checks, however recently the last one did. */
    public function markDue(): void
    {
        if ($this->state() !== []) {
            $this->writeState(['attempted_at' => null]);
        }
    }

    /**
     * One run at a time: the scheduler's mutex does not cover `pae recipes:update`.
     *
     * @return resource|null the held lock, null when another run holds it
     */
    public function lock()
    {
        $this->ensureDirectory($this->root);
        $handle = @fopen($this->root.'/.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open {$this->root}/.lock.");
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param  resource  $handle */
    public function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** Deletes a tree without following a link inside it. */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path.'/'.$entry);
            }
        }
        @rmdir($path);
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}.");
        }
    }
}
