<?php

namespace App\Lib\Deploy\Platform;

use App\Lib\Deploy\Compose\AppRoot;

/**
 * The documentation site a library repository is deployed as: the one folder of FOLDERS whose own detection a site
 * generator wins (jekyll's docs/, vite's VitePress), served as the decision's `app_root`. Between several there is no
 * guessing: the root keeps its own result, and SITES names them.
 */
final class LibraryDocsSite
{
    /** Where a repository keeps the site it publishes. */
    public const FOLDERS = ['docs', 'website', 'site', 'documentation', 'www'];

    /** Every site found, served or not, each as its app_root, platform and label. */
    public const SITES = 'docs_sites';

    /** A repository that says how it runs keeps saying it. */
    private const RUNS_ITSELF = [Strategies::DOCKERFILE, Strategies::COMPOSE, Strategies::PAEMD];

    /**
     * $root, or the library's documentation site in its place; with several sites, $root marked with them.
     *
     * @param  array{manifest: PlatformManifest, decision: array<string, mixed>}|null  $root  the walk's answer at the root
     * @return array{manifest: PlatformManifest, decision: array<string, mixed>}|null
     */
    public static function resolve(ProjectContext $context, ?array $root, ?string $directory = null): ?array
    {
        $found = self::found($context, $root, $directory);
        if (count($found) === 1) {
            return self::served($context, $found);
        }
        if ($found === [] || $root === null) {
            return $root;
        }
        $root['decision'][self::SITES] = self::described($found);

        return $root;
    }

    /**
     * The sites of a library no recipe claimed at all: there is no root hit to mark, so the caller's own answer carries them.
     *
     * @return list<array{app_root: string, platform: string, label: string}>
     */
    public static function unserved(ProjectContext $context, ?string $directory = null): array
    {
        $found = self::found($context, null, $directory);

        return count($found) > 1 ? self::described($found) : [];
    }

    /**
     * What a decision did with a library's documentation sites, as one sentence for the deploy log and the inspect
     * verdict; null when it found none.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function explain(array $decision): ?string
    {
        $sites = is_array($decision[self::SITES] ?? null) ? array_values(array_filter($decision[self::SITES], 'is_array')) : [];
        if ($sites === []) {
            return null;
        }
        $named = array_map(static fn (array $site): string => ($site['app_root'] ?? '').'/ ('.($site['label'] ?? '').')', $sites);
        if (count($sites) === 1 && ($sites[0]['app_root'] ?? null) === AppRoot::relative($decision)) {
            return 'The repository is a library with nothing to run; deploying its documentation site in '.$named[0];
        }

        return 'The repository is a library with documentation sites in '.self::listing($named)
            .'; deploying none of them, as nothing says which one it publishes';
    }

    /** @param  list<string>  $items */
    private static function listing(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }

    /**
     * The context a decision's commands resolve in: the site's folder for a documentation site, whose detection ran there.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function contextFor(ProjectContext $context, array $decision): ProjectContext
    {
        $appRoot = AppRoot::relative($decision);
        $served = array_filter(
            is_array($decision[self::SITES] ?? null) ? $decision[self::SITES] : [],
            static fn (mixed $site): bool => is_array($site) && ($site['app_root'] ?? null) === $appRoot
        );

        return $appRoot !== '' && $served !== [] ? ProjectContext::at($context->path($appRoot)) : $context;
    }

    /**
     * @param  array{manifest: PlatformManifest, decision: array<string, mixed>}|null  $root
     * @return array<string, array{manifest: PlatformManifest, decision: array<string, mixed>}> by folder
     */
    private static function found(ProjectContext $context, ?array $root, ?string $directory): array
    {
        if (! self::mayReplace($root) || ! LibraryRepository::at($context, self::runsNothing($root))) {
            return [];
        }
        $sites = [];
        foreach (self::FOLDERS as $folder) {
            $hit = self::siteIn($context, $folder, $directory);
            if ($hit !== null) {
                $sites[$folder] = $hit;
            }
        }

        return $sites;
    }

    /**
     * Whether $directory's own name says it holds a site: one of FOLDERS, alone or joined to another word (`docs-web`).
     */
    public static function namesSiteFolder(string $directory): bool
    {
        $words = preg_split('/[-_.]/', strtolower(basename($directory))) ?: [];

        return array_intersect($words, self::FOLDERS) !== [];
    }

    /**
     * The site generator's hit for $folder of $context, null when it is not a documentation site.
     *
     * @return array{manifest: PlatformManifest, decision: array<string, mixed>}|null
     */
    public static function siteIn(ProjectContext $context, string $folder, ?string $directory = null): ?array
    {
        $dir = $context->path($folder);
        if (! is_dir($dir) || is_link($dir)) {
            return null;
        }
        $hit = PlatformSelector::walk(ProjectContext::at($dir), $directory);

        return $hit !== null && self::isSite($hit['decision']) ? $hit : null;
    }

    /** @param  array{manifest: PlatformManifest, decision: array<string, mixed>}|null  $root */
    private static function mayReplace(?array $root): bool
    {
        if ($root === null) {
            return true;
        }
        $strategy = (string) ($root['decision']['strategy'] ?? '');

        return ! in_array($strategy, self::RUNS_ITSELF, true) && ! self::isSite($root['decision']);
    }

    /** @param  array{manifest: PlatformManifest, decision: array<string, mixed>}|null  $root */
    private static function runsNothing(?array $root): bool
    {
        return $root === null || ($root['decision']['strategy'] ?? null) === Strategies::FALLBACK;
    }

    /** @param  array<string, mixed>  $decision */
    private static function isSite(array $decision): bool
    {
        $strategy = (string) ($decision['strategy'] ?? '');

        return Strategies::isSiteGenerator($strategy)
            || ($strategy === Strategies::ASTRO && ($decision['runtime'] ?? null) === PlatformManifest::RUNTIME_NGINX);
    }

    /**
     * @param  array<string, array{manifest: PlatformManifest, decision: array<string, mixed>}>  $found
     * @return array{manifest: PlatformManifest, decision: array<string, mixed>}
     */
    private static function served(ProjectContext $context, array $found): array
    {
        $folder = (string) array_key_first($found);
        $hit = $found[$folder];
        $hit['decision'] = WorkspaceDocsSite::adapt($context, $folder, $hit['decision']);
        $hit['decision']['app_root'] = $folder;
        $hit['decision'][self::SITES] = self::described($found);

        return $hit;
    }

    /**
     * @param  array<string, array{manifest: PlatformManifest, decision: array<string, mixed>}>  $found
     * @return list<array{app_root: string, platform: string, label: string}>
     */
    private static function described(array $found): array
    {
        $sites = [];
        foreach ($found as $folder => $hit) {
            $sites[] = [
                'app_root' => (string) $folder,
                'platform' => (string) ($hit['decision']['platform'] ?? $hit['manifest']->id),
                'label' => (string) ($hit['decision']['label'] ?? $hit['manifest']->label),
            ];
        }

        return $sites;
    }
}
