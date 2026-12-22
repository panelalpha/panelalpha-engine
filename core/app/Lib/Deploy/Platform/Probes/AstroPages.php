<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\JsWorkspaceMembers;

/**
 * Where an Astro project's pages are, for a static build that wrote none: a repository can keep a stub astro.config
 * and the astro dependency at its root, with the site in a nested package that no workspace declaration names
 * (an Nx layout: apps/ddd-toolbox). Astro then builds 0 pages into dist/ and the deploy fails on the missing
 * index.html, with nothing saying that the pages exist somewhere else.
 */
final class AstroPages
{
    private const CONFIG = 'astro.config';

    /** Astro's pages directory, under its `srcDir`. */
    private const PAGES = 'pages';

    /** Astro's own `srcDir` key, not a Vite or integration option ({@see JsConfigText}). */
    private const SRC_DIR = '/\bsrcDir\s*:\s*([\'"`])([^\'"`$]+)\1/';

    /** A folder below the root that is never a project of its own. */
    private const SKIP = ['node_modules', 'vendor', 'dist', 'build', 'coverage', 'public', 'storage', '.git'];

    /** A nested package's own folders are looked at one level below a top folder such as apps/ or packages/. */
    private const MAX_NESTED = 64;

    /**
     * The sentence the deploy log gets instead of "the project has no index.html outside dist/", when the Astro build
     * wrote no pages because the config it ran from has none; null when that config has pages of its own.
     */
    public static function noPagesNote(string $root): ?string
    {
        $root = rtrim($root, '/');
        $pages = self::pagesDirectory($root);
        if (self::hasPages($root, $pages)) {
            return null;
        }
        $lead = ProjectContext::firstConfigContents($root, self::CONFIG) !== null
            ? "The astro.config at the repository root has no {$pages}, so Astro built 0 pages."
            : "The build ran at the repository root, which has no astro.config and no {$pages}, so Astro built 0 pages.";
        $site = self::nestedSite($root);
        if ($site === null) {
            return $lead;
        }

        return $lead." The Astro site is in {$site['dir']}/ (its own astro.config and {$site['pages']}), "
            .'which this build does not run: build that folder, or move the site to the repository root.';
    }

    /** Astro's pages directory for the config in $dir, from its literal `srcDir` or Astro's default `src`. */
    private static function pagesDirectory(string $dir): string
    {
        $config = JsConfigText::of((string) ProjectContext::firstConfigContents($dir, self::CONFIG));
        $src = trim((string) preg_replace('#^(?:\./)+#', '', $config->ownMatches(self::SRC_DIR)[0][2] ?? 'src'), '/');
        if ($src === '' || $src === '.' || in_array('..', explode('/', $src), true)) {
            $src = 'src';
        }

        return $src.'/'.self::PAGES;
    }

    /** Whether $dir holds $pages with at least one entry, which is what makes Astro write a page. */
    private static function hasPages(string $dir, string $pages): bool
    {
        foreach (ProjectContext::entries($dir.'/'.$pages) as $entry) {
            if ($entry !== '.' && $entry !== '..' && $entry[0] !== '.') {
                return true;
            }
        }

        return false;
    }

    /**
     * The one Astro project below $root with a config and pages of its own: a workspace member, or a package one or
     * two folders down (apps/x). Null when there is none or several, since the note must not guess between them.
     *
     * @return array{dir: string, pages: string}|null
     */
    private static function nestedSite(string $root): ?array
    {
        $package = ProjectContext::readPackageJson($root) ?? [];
        $candidates = array_values(array_unique([
            ...JsWorkspaceMembers::directories($package, $root),
            ...self::nestedPackages($root),
        ]));
        $sites = [];
        foreach ($candidates as $dir) {
            $abs = $root.'/'.$dir;
            if (ProjectContext::firstConfigContents($abs, self::CONFIG) === null) {
                continue;
            }
            $pages = self::pagesDirectory($abs);
            if (self::hasPages($abs, $pages)) {
                $sites[$dir] = $pages;
            }
        }

        return count($sites) === 1
            ? ['dir' => (string) array_key_first($sites), 'pages' => (string) reset($sites)]
            : null;
    }

    /**
     * Packages of an Nx-style layout that declares no workspaces: a folder with a package.json (apps/x, libs/x), or a
     * top folder such as apps/ holding them.
     *
     * @return list<string>
     */
    private static function nestedPackages(string $root): array
    {
        $found = [];
        foreach (self::directories($root) as $child) {
            if (is_file($root.'/'.$child.'/package.json')) {
                $found[] = $child;

                continue;
            }
            foreach (self::directories($root.'/'.$child) as $grandchild) {
                if (is_file($root.'/'.$child.'/'.$grandchild.'/package.json')) {
                    $found[] = $child.'/'.$grandchild;
                }
            }
        }

        return array_slice($found, 0, self::MAX_NESTED);
    }

    /** @return list<string> */
    private static function directories(string $dir): array
    {
        $dirs = [];
        foreach (ProjectContext::entries($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.' || in_array($entry, self::SKIP, true)) {
                continue;
            }
            if (is_dir($dir.'/'.$entry) && ! is_link($dir.'/'.$entry)) {
                $dirs[] = $entry;
            }
        }

        return $dirs;
    }
}
