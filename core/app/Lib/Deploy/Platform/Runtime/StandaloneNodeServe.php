<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Template\Template;
use App\System\Privileged;

/**
 * Serving a host-compiled JS server out of stock Node: Nitro (Nuxt, TanStack Start) compiles to
 * `.output/server` with dependencies inlined, and the serve script starts whichever entry exists.
 */
class StandaloneNodeServe
{
    public const FILENAME = 'panelalpha.serve.mjs';

    /**
     * Server files a host compile might produce, first match wins; the serve
     * script is rendered with the same list.
     *
     * @var list<string>
     */
    public const ENTRIES = [
        '.output/server/index.mjs',
        '.output/server/index.js',
        'dist/server/server.js',
        'dist/server/index.js',
        'dist/server/index.mjs',
    ];

    /**
     * Strategies whose build emits a self-contained server folder.
     *
     * @var list<string>
     */
    public const STRATEGIES = ['nuxt', 'tanstack-start'];

    /**
     * Output directories the serve script may read; all are bind-mounted so
     * the runtime probe works whichever the build emitted.
     *
     * @var list<string>
     */
    private const VOLUME_SOURCES = ['.output', 'dist'];

    /** Deep enough for `apps/web/.output/server/index.mjs`. */
    private const NESTED_MAX_DEPTH = 5;

    private const BUN = 'bun';

    private const NODE = 'node';

    /**
     * @param  callable(string): bool  $exists
     */
    public static function firstEntry(string $projectDir, callable $exists): ?string
    {
        $root = rtrim($projectDir, '/');
        foreach (self::ENTRIES as $relative) {
            if ($exists($root.'/'.$relative)) {
                return $relative;
            }
        }

        return null;
    }

    /**
     * Lists Nitro server entries below the project. Nitro writes `.output`
     * beside the Vite root, which a workspace (wemux) keeps in apps/web.
     *
     * @return list<string>
     */
    public static function nestedEntriesArgv(string $projectDir): array
    {
        return Privileged::files()->nitroServerEntries($projectDir, self::NESTED_MAX_DEPTH);
    }

    /**
     * The `.output` directories in that listing, relative and sorted, the root's own left out.
     *
     * @return list<string>
     */
    public static function nestedOutputDirs(string $projectDir, string $listing): array
    {
        $root = rtrim($projectDir, '/').'/';
        $dirs = [];
        foreach (preg_split('/\R/', trim($listing)) ?: [] as $line) {
            if (! str_starts_with($line, $root)
                || str_starts_with(substr($line, strlen($root)), '.output/')
                || preg_match('#^(.+/\.output)/server/index\.m?js$#', substr($line, strlen($root)), $m) !== 1
            ) {
                continue;
            }
            $dirs[$m[1]] = true;
        }
        ksort($dirs);

        return array_keys($dirs);
    }

    /**
     * Below $prefix, the folder of the workspace app that built them, '' for the checkout's root.
     *
     * @return list<string>
     */
    public static function volumeSources(string $prefix = ''): array
    {
        $prefix = trim($prefix, '/');

        return array_map(
            static fn (string $dir): string => $prefix === '' ? $dir : $prefix.'/'.$dir,
            self::VOLUME_SOURCES
        );
    }

    /** The folder holding $outputDirectory, a served Nitro output such as `apps/web/.output`; '' for the root's. */
    public static function outputPrefix(?string $outputDirectory): string
    {
        $dir = trim((string) $outputDirectory, '/');
        if (! in_array(basename($dir), self::VOLUME_SOURCES, true)) {
            return '';
        }
        $parent = dirname($dir);

        return $parent === '.' ? '' : $parent;
    }

    public static function missingEntryMessage(): string
    {
        return 'Build finished but no server entry was produced ('.implode(', ', self::ENTRIES).')';
    }

    /**
     * bun.lock projects compile and run under bun, everything else on node:
     * mixing the two leaves bun-only packages unresolved at request time.
     */
    public static function startCommand(string $image): string
    {
        $binary = $image === HostNodeBuild::BUN_IMAGE ? self::BUN : self::NODE;

        return $binary.' '.self::FILENAME;
    }

    public static function script(): string
    {
        return Template::named('script/standalone-serve')->render([
            'entries' => self::entriesLiteral(),
        ]);
    }

    public static function isStandaloneStrategy(?string $strategy): bool
    {
        return $strategy !== null && in_array($strategy, self::STRATEGIES, true);
    }

    /** The entry list as the JS array literal the script declares. */
    private static function entriesLiteral(): string
    {
        $items = array_map(
            static fn (string $entry): string => "  '".$entry."',",
            self::ENTRIES
        );

        return implode("\n", array_merge(['['], $items, [']']));
    }
}
