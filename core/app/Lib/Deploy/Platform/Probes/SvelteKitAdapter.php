<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * The SvelteKit adapter svelte.config imports (vite.config in SvelteKit 3), which decides what the build writes:
 * an HTML tree, `build/index.js`, or (platform adapters, adapter-auto) nothing a server here can run.
 */
final class SvelteKitAdapter
{
    /** Adapters whose output only their own platform can serve. */
    public const PLATFORM_ONLY = [
        'auto' => null,
        'cloudflare' => 'Cloudflare',
        'cloudflare-workers' => 'Cloudflare Workers',
        'vercel' => 'Vercel',
        'netlify' => 'Netlify',
    ];

    private const CONFIGS = ['svelte.config.js', 'svelte.config.mjs', 'svelte.config.ts', 'svelte.config.cjs'];

    /** The adapters a Cloudflare Workers project builds with. */
    private const CLOUDFLARE = ['cloudflare', 'cloudflare-workers'];

    private const WRANGLER_CONFIGS = ['wrangler.jsonc', 'wrangler.json', 'wrangler.toml'];

    /** Wrangler bindings to Workers services a Node server here does not have, with what to call them. */
    private const WORKERS_BINDINGS = [
        'd1_databases' => 'a D1 database',
        'r2_buckets' => 'an R2 bucket',
        'kv_namespaces' => 'a KV namespace',
        'durable_objects' => 'Durable Objects',
        'queues' => 'a queue',
        'hyperdrive' => 'Hyperdrive',
        'vectorize' => 'a Vectorize index',
    ];

    /** SvelteKit's route files that run on a server: only adapter-node (or a platform) can serve them, never adapter-static. */
    private const SERVER_ROUTE = '~^\+(?:(?:page|layout)\.server|server)\.[cm]?[jt]s$~';

    /** The server hooks SvelteKit loads from src/ on every request. */
    private const SERVER_HOOKS = ['hooks.server.js', 'hooks.server.ts', 'hooks.server.mjs', 'hooks.server.mts'];

    /** Directory levels under src/routes searched for a server route; deeper apps have one higher up too. */
    private const MAX_ROUTE_DEPTH = 12;

    /** Where SvelteKit 3 takes the adapter, passed to its Vite plugin, when svelte.config does not name one. */
    private const VITE_CONFIGS = [
        'vite.config.js', 'vite.config.mjs', 'vite.config.ts',
        'vite.config.cjs', 'vite.config.mts', 'vite.config.cts',
    ];

    /**
     * `static`, `node`, `auto`, ... for `@sveltejs/adapter-<x>`, or null when no config imports one,
     * or one imports more than one (a config choosing by environment).
     */
    public static function configured(ProjectContext $context): ?string
    {
        return self::configuredIn($context)['adapter'] ?? null;
    }

    /**
     * The adapter and the file importing it: svelte.config, else vite.config when svelte.config imports none.
     *
     * @return ?array{adapter: string, file: string}
     */
    public static function configuredIn(ProjectContext $context): ?array
    {
        foreach ([self::CONFIGS, self::VITE_CONFIGS] as $names) {
            [$file, $text] = self::firstConfig($context, $names);
            $adapters = self::importedAdapters($text);
            if (count($adapters) > 1) {
                return null;
            }
            if ($file !== null && $adapters !== []) {
                return ['adapter' => $adapters[0], 'file' => $file];
            }
        }

        return null;
    }

    /**
     * The first of $names the project has, with its text; [null, ''] when it has none.
     *
     * @param  list<string>  $names
     * @return array{0: ?string, 1: string}
     */
    private static function firstConfig(ProjectContext $context, array $names): array
    {
        foreach ($names as $name) {
            $text = $context->contents($name);
            if ($text !== null) {
                return [$name, $text];
            }
        }

        return [null, ''];
    }

    /** @return list<string> the adapters imported outside comments; a commented-out import is not the config's */
    private static function importedAdapters(string $text): array
    {
        preg_match_all(
            '~(?:\bfrom|\bimport|\brequire\s*\()\s*[\'"]@sveltejs/adapter-([a-z0-9-]+)[\'"]~',
            JsConfigText::withoutComments($text),
            $m
        );

        return array_values(array_unique($m[1]));
    }

    /**
     * What ties a project built with a Cloudflare adapter to the Workers runtime, such as
     * "wrangler.jsonc binds a D1 database and an R2 bucket"; null when nothing does, or the adapter is another.
     * Reads only the configs a tree inspection fetches, so inspect and a clone give the same answer.
     *
     * @param  array{adapter: string, file: string}  $configured
     */
    public static function workersRuntime(ProjectContext $context, array $configured): ?string
    {
        if (! in_array($configured['adapter'], self::CLOUDFLARE, true)) {
            return null;
        }
        [$wrangler, $text] = self::firstConfig($context, self::WRANGLER_CONFIGS);
        if ($wrangler !== null) {
            $bound = [];
            foreach (self::WORKERS_BINDINGS as $key => $label) {
                // `"key":` (JSON), `key =` or `[[key]]` (TOML) opening a line; a commented-out binding does not count.
                if (preg_match('~^\s*(?:"'.$key.'"\s*:|'.$key.'\s*=|\[\[?\s*'.$key.'\s*\])~m', $text) === 1) {
                    $bound[] = $label;
                }
            }
            if ($bound !== []) {
                $last = array_pop($bound);

                return "{$wrangler} binds ".($bound === [] ? $last : implode(', ', $bound)." and {$last}");
            }
        }
        $config = (string) $context->contents($configured['file']);
        if (preg_match('~[\'"](cloudflare:[a-z]+)[\'"]~', $config, $m) === 1) {
            return "{$configured['file']} names {$m[1]}";
        }

        return null;
    }

    /**
     * The first file that makes the app need a server, such as `src/hooks.server.js` or `src/routes/login/+page.server.js`;
     * null when it has none. A tree inspection writes every file of the tree, empty, so inspect and a clone agree.
     */
    public static function serverCode(ProjectContext $context): ?string
    {
        foreach (self::SERVER_HOOKS as $hooks) {
            if ($context->isFile('src/'.$hooks)) {
                return 'src/'.$hooks;
            }
        }

        return self::serverRoute($context->projectDir, 'src/routes');
    }

    /** Breadth first, names sorted, so the shallowest route is named and the answer never depends on scandir order. */
    private static function serverRoute(string $root, string $routes): ?string
    {
        $level = [$routes];
        for ($depth = 0; $level !== [] && $depth <= self::MAX_ROUTE_DEPTH; $depth++) {
            $next = [];
            foreach ($level as $relative) {
                $entries = ProjectContext::entries($root.'/'.$relative);
                sort($entries);
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..' || $entry === 'node_modules') {
                        continue;
                    }
                    $path = $relative.'/'.$entry;
                    if (is_link($root.'/'.$path)) {
                        continue; // never followed out of the checkout, nor round in a loop
                    }
                    if (is_dir($root.'/'.$path)) {
                        $next[] = $path;
                    } elseif (preg_match(self::SERVER_ROUTE, $entry) === 1) {
                        return $path;
                    }
                }
            }
            $level = $next;
        }

        return null;
    }

    /**
     * Why a project configured for $adapter cannot be served here, or null when it can. $workersRuntime (from
     * workersRuntime()) replaces the advice to switch adapters, which a project built on Workers services cannot follow.
     * $serverCode (from serverCode()) narrows the advice to adapter-node: adapter-static cannot build server routes.
     */
    public static function refusal(
        string $adapter,
        string $file = 'svelte.config',
        ?string $workersRuntime = null,
        ?string $serverCode = null
    ): ?string {
        if (! array_key_exists($adapter, self::PLATFORM_ONLY)) {
            return null;
        }
        if ($workersRuntime !== null) {
            return "{$file} uses @sveltejs/adapter-{$adapter}, and the app is built on Cloudflare Workers services "
                ."({$workersRuntime}), so it runs only on Cloudflare: switching the adapter is not enough. Deploy it to "
                .'Cloudflare, or port it to @sveltejs/adapter-node with a database and file storage a Node server can use.';
        }
        $platform = self::PLATFORM_ONLY[$adapter];
        $head = $platform === null
            ? "{$file} uses @sveltejs/adapter-auto, which writes no output outside Vercel, Netlify or Cloudflare."
            : "{$file} uses @sveltejs/adapter-{$adapter}, which builds for {$platform} only.";

        if ($serverCode !== null) {
            return $head." The app has server code ({$serverCode}), which @sveltejs/adapter-static cannot build: switch "
                ."it to @sveltejs/adapter-node (a Node server) in package.json and {$file} to deploy it here.";
        }

        return $head.' Switch it to @sveltejs/adapter-node (a Node server) or @sveltejs/adapter-static '
            .'(a static site) to deploy it here.';
    }
}
