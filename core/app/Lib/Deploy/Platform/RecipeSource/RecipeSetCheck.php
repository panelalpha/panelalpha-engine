<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\AppConfig\AppConfigDirectory;
use App\Lib\Deploy\Platform\AppConfig\AppConfigLocator;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Deploy\Platform\SourceRecipes;
use Illuminate\Support\Facades\Log;

/**
 * Checks a downloaded tree before it is switched to, and fixes what it can in place: every recipe is read the way a
 * deploy reads it, and one that fails is replaced by its copy in the set in use, or left out. Only a tree that is no
 * recipe set at all is refused whole.
 */
final class RecipeSetCheck
{
    private const HOST = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i';

    /**
     * @param  ?string  $previous  the set in use, whose copy of a recipe stands in for a broken new one
     * @return array{recipes: int, left_out: array<string, string>, kept: list<string>}
     *
     * @throws UnusableRecipeSet
     */
    public function check(string $tree, ?string $previous = null): array
    {
        $tree = rtrim($tree, '/');
        $links = self::linksIn($tree);
        $this->dropNonHosts($tree);

        $directories = SourceRecipes::directories($tree);
        if ($directories === []) {
            throw new UnusableRecipeSet('The download holds no recipes: expected <host>/<owner>/<repo>/panelalpha.yaml at its top.');
        }

        $leftOut = [];
        $kept = [];
        foreach ($directories as $slug => $dir) {
            $problem = self::problem($slug, $dir, $links);
            if ($problem === null) {
                continue;
            }
            RecipeStore::removeTree($dir);
            $old = $previous === null ? null : rtrim($previous, '/').'/'.$slug;
            if ($old !== null && is_dir($old) && self::copyTree($old, $dir)) {
                $kept[] = $slug;
            } else {
                RecipeStore::removeTree($dir);
            }
            $leftOut[$slug] = $problem;
            Log::warning('Downloaded recipe '.$slug.' left out: '.$problem);
        }

        return [
            'recipes' => count($directories) - count($leftOut) + count($kept),
            'left_out' => $leftOut,
            'kept' => $kept,
        ];
    }

    /**
     * Why the recipe cannot be used, or null: read as a deploy reads it, and with no link in it, which the root broker
     * would not follow.
     *
     * @param  list<string>  $links  paths of the links in the tree
     */
    private static function problem(string $slug, string $dir, array $links): ?string
    {
        foreach ($links as $link) {
            if ($link === $dir || str_starts_with($link, $dir.'/')) {
                return 'it holds a symbolic link ('.substr($link, strlen($dir) + 1).')';
            }
        }

        try {
            $config = AppConfigDirectory::read(new LocalAppConfigSource, $dir, true, AppConfigLocator::recipeSubject($slug));
            SourceRecipes::fromAppConfig($config, $slug, SourceRecipes::checksDirectory($dir));
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Every link in the tree; one that points out of it refuses the whole download.
     *
     * @return list<string>
     *
     * @throws UnusableRecipeSet
     */
    private static function linksIn(string $tree): array
    {
        $links = [];
        $pending = [$tree];
        while ($pending !== []) {
            $dir = array_pop($pending);
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir.'/'.$entry;
                if (is_link($path)) {
                    if (! self::staysInside($tree, $path, (string) readlink($path))) {
                        throw new UnusableRecipeSet('The download links out of its own tree: '.substr($path, strlen($tree) + 1).'.');
                    }
                    $links[] = $path;
                } elseif (is_dir($path)) {
                    $pending[] = $path;
                } elseif (! is_file($path)) {
                    throw new UnusableRecipeSet('The download holds a special file: '.substr($path, strlen($tree) + 1).'.');
                }
            }
        }

        return $links;
    }

    private static function staysInside(string $tree, string $link, string $target): bool
    {
        if ($target === '' || str_starts_with($target, '/')) {
            return false;
        }
        $parts = [];
        $relative = substr(dirname($link), strlen($tree));
        foreach (explode('/', trim($relative, '/').'/'.$target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return false;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return true;
    }

    /** A top-level directory that is no host name is the repository's own (docs, scripts), never a recipe. */
    private function dropNonHosts(string $tree): void
    {
        foreach (scandir($tree) ?: [] as $entry) {
            $path = $tree.'/'.$entry;
            if (str_starts_with($entry, '.') || str_starts_with($entry, '_') || ! is_dir($path) || is_link($path)) {
                continue;
            }
            if (preg_match(self::HOST, $entry) !== 1) {
                RecipeStore::removeTree($path);
            }
        }
    }

    private static function copyTree(string $from, string $to): bool
    {
        if (! @mkdir($to, 0755, true) && ! is_dir($to)) {
            return false;
        }
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $source = $from.'/'.$entry;
            $target = $to.'/'.$entry;
            if (is_link($source)) {
                return false;
            }
            if (is_dir($source)) {
                if (! self::copyTree($source, $target)) {
                    return false;
                }
            } elseif (! @copy($source, $target) || ! @chmod($target, fileperms($source) & 0777)) {
                return false;
            }
        }

        return true;
    }
}
