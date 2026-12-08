<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\PlatformProbe;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\SampleDirectory;

/**
 * The Next.js app in a workspace below the repository root, by the directory that actually holds `pages/` or
 * `app/` — `next build` refuses to run anywhere else ("Couldn't find any `pages` or `app` directory").
 *
 * A dependency on `next` is not that evidence. A monorepo root lists it for `eslint-config-next`, and a component
 * library under `packages/` lists it because it imports it as a peer; both deployed the root, which is not an app.
 * The workspace globs the repository declares (`package.json` `workspaces`, `pnpm-workspace.yaml`) are followed,
 * with the groups monorepos use without declaring them as a fallback. Yields `workspace_relative`.
 */
final class NextWorkspaceProbe implements PlatformProbe
{
    /**
     * Preferred workspace package basenames when several qualify; higher wins (storefront/web over docs/admin).
     *
     * @var array<string, int>
     */
    private const WORKSPACE_NAME_SCORE = [
        'web' => 100,
        'storefront' => 95,
        'next' => 90,
        'app' => 85,
        'site' => 80,
        'frontend' => 75,
        'dashboard' => 70,
        'website' => 65,
        'marketing' => 40,
        'docs' => 20,
        'admin' => 15,
    ];

    /** Groups probed when the repository declares no workspace globs of its own, in tie-break order. */
    private const WORKSPACE_GROUPS = ['apps', 'packages', 'clients', 'web', 'projects'];

    /** Where a package keeps its routes, relative to its own root. */
    private const ROUTE_DIRECTORIES = ['app', 'pages', 'src/app', 'src/pages'];

    /** Bounds on a `**` glob and on one search, so a customer's tree cannot stall detection. */
    private const MAX_GLOB_DEPTH = 4;

    private const MAX_DIRECTORIES = 400;

    public function id(): string
    {
        return 'next-workspace';
    }

    public function evaluate(ProjectContext $context): bool|array
    {
        if (self::looksLikeApp(self::shape($context->projectDir))) {
            return ['workspace_relative' => ''];
        }

        $best = self::bestCandidate($context->projectDir);
        if ($best !== null && $best['app']) {
            return self::workspaceData($best['record']);
        }

        // Next installed at the root and no workspace app: this root is what the repository deploys, even with its
        // routes somewhere this probe does not know. A workspace package that merely lists Next is a library.
        if ($context->hasDep('next')) {
            return ['workspace_relative' => ''];
        }

        return $best !== null ? self::workspaceData($best['record']) : false;
    }

    /**
     * @param  array{dir: string, relative: string, package: array<mixed>}  $workspace
     * @return array<string, mixed>
     */
    private static function workspaceData(array $workspace): array
    {
        $relative = $workspace['relative'];
        $data = ['workspace_relative' => $relative];

        $name = trim((string) ($workspace['package']['name'] ?? ''));
        if ($name !== '') {
            $data['workspace_package'] = $name;
        }
        $slug = basename($relative);
        if ($slug !== '' && $slug !== '.' && $slug !== '/') {
            $data['workspace_slug'] = $slug;
        }

        return $data;
    }

    /**
     * The best package below the root: one that looks like an app (routes, or its own Next config) before one that
     * merely lists Next, then by name score, then the first found.
     *
     * @return ?array{dir: string, relative: string, package: array<mixed>}
     */
    public static function findWorkspaceApp(string $projectDir): ?array
    {
        $best = self::bestCandidate($projectDir);

        return $best['record'] ?? null;
    }

    /**
     * The best package below the root, with whether it looks like an app: an app before a package that merely
     * lists Next, then by name score, then the first found. A package inside a test or example group (`e2e/nextjs`)
     * is never the app; one named `docs` keeps its low score.
     *
     * @return ?array{record: array{dir: string, relative: string, package: array<mixed>}, app: bool}
     */
    private static function bestCandidate(string $projectDir): ?array
    {
        $projectDir = rtrim($projectDir, '/');
        $best = null;
        $bestApp = false;
        $bestScore = PHP_INT_MIN;

        foreach (self::candidateDirectories($projectDir) as $relative) {
            $candidate = SampleDirectory::contains(dirname($relative)) ? null : self::candidate($projectDir.'/'.$relative, $relative);
            if ($candidate === null) {
                continue;
            }
            [$record, $shape, $score] = $candidate;

            $isApp = self::looksLikeApp($shape);
            if ($best !== null
                && ($bestApp === $isApp ? $score <= $bestScore : $bestApp)
            ) {
                continue;
            }

            $best = $record;
            $bestApp = $isApp;
            $bestScore = $score;
        }

        return $best === null ? null : ['record' => $best, 'app' => $bestApp];
    }

    /**
     * The directories a workspace package can live in: those its own globs name, then the children of the common
     * groups, then `web` itself. Relative to the project root, in a stable order.
     *
     * @return list<string>
     */
    private static function candidateDirectories(string $projectDir): array
    {
        $directories = [];
        $seen = [];
        $budget = self::MAX_DIRECTORIES;

        foreach (self::workspacePatterns($projectDir) as $pattern) {
            foreach (self::expand($projectDir, $pattern, $budget) as $relative) {
                if (! isset($seen[$relative])) {
                    $seen[$relative] = true;
                    $directories[] = $relative;
                }
            }
        }

        foreach (self::WORKSPACE_GROUPS as $group) {
            $base = $projectDir.'/'.$group;
            if (! is_dir($base)) {
                continue;
            }
            foreach (ProjectContext::entries($base) as $name) {
                if ($name === '.' || $name === '..' || ! is_dir($base.'/'.$name)) {
                    continue;
                }
                $relative = $group.'/'.$name;
                if (! isset($seen[$relative])) {
                    $seen[$relative] = true;
                    $directories[] = $relative;
                }
            }
        }

        if (is_file($projectDir.'/web/package.json') && ! is_dir($projectDir.'/web/web') && ! isset($seen['web'])) {
            $directories[] = 'web';
        }

        return $directories;
    }

    /**
     * The workspace globs the repository declares: `package.json` `workspaces` (list or `packages`) and the
     * `packages:` list of `pnpm-workspace.yaml`. Absolute, negated and escaping patterns are dropped.
     *
     * @return list<string>
     */
    private static function workspacePatterns(string $projectDir): array
    {
        $patterns = [];

        $package = ProjectContext::readPackageJson($projectDir);
        if ($package !== null) {
            $workspaces = $package['workspaces'] ?? null;
            if (is_array($workspaces) && isset($workspaces['packages'])) {
                $workspaces = $workspaces['packages'];
            }
            if (is_array($workspaces)) {
                foreach ($workspaces as $workspace) {
                    if (is_string($workspace)) {
                        $patterns[] = $workspace;
                    }
                }
            }
        }

        foreach (self::pnpmWorkspacePatterns($projectDir) as $pattern) {
            $patterns[] = $pattern;
        }

        $clean = [];
        foreach ($patterns as $pattern) {
            $pattern = trim($pattern);
            if ($pattern === '' || str_starts_with($pattern, '!') || str_starts_with($pattern, '/')
                || preg_match('#(^|/)\.\.(/|$)#', $pattern) === 1
            ) {
                continue;
            }
            $clean[] = trim($pattern, " \t\n\r\0\x0B/");
        }

        return array_values(array_unique($clean));
    }

    /**
     * The `packages:` list of `pnpm-workspace.yaml`, which is where a pnpm monorepo declares its globs; a top-level
     * key after it (`catalog:`) ends the list.
     *
     * @return list<string>
     */
    private static function pnpmWorkspacePatterns(string $projectDir): array
    {
        $raw = AccountHomeRead::contents($projectDir.'/pnpm-workspace.yaml');
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $patterns = [];
        $inPackages = false;
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            if (preg_match('/^\s*packages\s*:/', $line) === 1) {
                $inPackages = true;

                continue;
            }
            if (preg_match('/^\S/', $line) === 1) {
                $inPackages = false;

                continue;
            }
            if (! $inPackages) {
                continue;
            }
            if (preg_match('/^\s*-\s*["\']?(?<pattern>[^"\'#]+?)["\']?\s*(?:#.*)?$/', $line, $m) === 1) {
                $patterns[] = $m['pattern'];
            }
        }

        return $patterns;
    }

    /**
     * Every directory a workspace glob names: `*` matches one directory, `**` any number of them, up to
     * {@see self::MAX_GLOB_DEPTH} levels and one shared directory budget per search.
     *
     * @return list<string>
     */
    private static function expand(string $projectDir, string $pattern, int &$budget): array
    {
        $segments = array_values(array_filter(explode('/', $pattern), static fn (string $s): bool => $s !== '' && $s !== '.'));

        return self::expandSegments($projectDir, '', $segments, 0, $budget);
    }

    /**
     * @param  list<string>  $segments
     * @return list<string>
     */
    private static function expandSegments(
        string $projectDir,
        string $relative,
        array $segments,
        int $index,
        int &$budget
    ): array {
        if ($budget <= 0) {
            return [];
        }
        if ($index >= count($segments)) {
            return $relative === '' ? [] : [$relative];
        }

        $base = $relative === '' ? $projectDir : $projectDir.'/'.$relative;
        $segment = $segments[$index];

        if ($segment === '**') {
            // Zero levels: `libs/**/*` also names `libs/app`.
            $found = self::expandSegments($projectDir, $relative, $segments, $index + 1, $budget);
            if ($relative === '' || substr_count($relative, '/') < self::MAX_GLOB_DEPTH) {
                foreach (self::subdirectories($base) as $name) {
                    if (--$budget <= 0) {
                        break;
                    }
                    $found = array_merge(
                        $found,
                        self::expandSegments($projectDir, ltrim($relative.'/'.$name, '/'), $segments, $index, $budget)
                    );
                }
            }

            return $found;
        }

        if (strpbrk($segment, '*?[') !== false) {
            $found = [];
            foreach (self::subdirectories($base) as $name) {
                if (--$budget <= 0) {
                    break;
                }
                if (fnmatch(strtolower($segment), strtolower($name))) {
                    $found = array_merge(
                        $found,
                        self::expandSegments($projectDir, ltrim($relative.'/'.$name, '/'), $segments, $index + 1, $budget)
                    );
                }
            }

            return $found;
        }

        return is_dir($base.'/'.$segment)
            ? self::expandSegments($projectDir, ltrim($relative.'/'.$segment, '/'), $segments, $index + 1, $budget)
            : [];
    }

    /**
     * `scandir()` of $base without the entries no workspace ever holds: the dotfiles, `node_modules` and anything
     * the account cannot read.
     *
     * @return list<string>
     */
    private static function subdirectories(string $base): array
    {
        $directories = [];
        foreach (ProjectContext::entries($base) as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.') || $name === 'node_modules') {
                continue;
            }
            if (is_dir($base.'/'.$name)) {
                $directories[] = $name;
            }
        }

        return $directories;
    }

    /**
     * One package directory as a candidate: its Next evidence and score, or null when it is neither an app nor a
     * package that lists Next. A routes directory without Next is not a candidate — `src/app` is a common name in
     * projects that have nothing to do with Next.
     *
     * @return ?array{0: array{dir: string, relative: string, package: array<mixed>}, 1: array{next: bool, config: bool, routes: bool}, 2: int}
     */
    private static function candidate(string $dir, string $relative): ?array
    {
        $package = ProjectContext::readPackageJson($dir);
        if ($package === null) {
            return null;
        }

        $shape = self::shape($dir, $package);
        if (! $shape['next'] && ! $shape['config']) {
            return null;
        }

        return [
            ['dir' => $dir, 'relative' => $relative, 'package' => $package],
            $shape,
            self::score(basename($relative), $shape),
        ];
    }

    /**
     * What a directory shows: a dependency on Next, its own `next.config.*`, and a routes directory.
     *
     * @param  ?array<string, mixed>  $package  its package.json, read when null
     * @return array{next: bool, config: bool, routes: bool}
     */
    private static function shape(string $dir, ?array $package = null): array
    {
        return [
            'next' => $package !== null && ProjectContext::packageHasDep($package, 'next'),
            'config' => ProjectContext::firstConfigContents($dir, 'next.config') !== null,
            'routes' => self::hasRoutes($dir),
        ];
    }

    /** A Next app keeps its pages in one of {@see self::ROUTE_DIRECTORIES}. */
    private static function hasRoutes(string $dir): bool
    {
        foreach (self::ROUTE_DIRECTORIES as $route) {
            if (is_dir($dir.'/'.$route)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A directory is the app when it has a Next config of its own, or Next installed and the routes to build; a
     * dependency alone is a library (or a lint config), and a routes directory alone belongs to whatever else keeps
     * one (`src/app` in a PHP or Rails project).
     *
     * @param  array{next: bool, config: bool, routes: bool}  $shape
     */
    private static function looksLikeApp(array $shape): bool
    {
        return $shape['config'] || ($shape['next'] && $shape['routes']);
    }

    /**
     * A config of its own beats a bare dependency, and the name breaks the rest: Teable's nestjs-backend imports
     * Next to serve the app in apps/nextjs-app, and the listing order alone would pick the backend.
     *
     * @param  array{next: bool, config: bool, routes: bool}  $shape
     */
    private static function score(string $name, array $shape): int
    {
        $score = self::WORKSPACE_NAME_SCORE[strtolower($name)] ?? 50;
        if ($shape['next']) {
            $score += 5;
        }
        if ($shape['config']) {
            $score += 2;
        }
        if ($shape['routes']) {
            $score += 3;
        }

        return $score;
    }
}
