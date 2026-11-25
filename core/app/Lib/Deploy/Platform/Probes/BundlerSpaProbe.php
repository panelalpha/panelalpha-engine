<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\PlatformProbe;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;

/**
 * A single-page app whose `start` is only a bundler's dev server (which restart-loops in production), or with a
 * `build` and no `start`: what ships is the `build` output, served statically.
 */
final class BundlerSpaProbe implements PlatformProbe
{
    /** Anchored, so a command that also runs an entry file does not match. */
    private const DEV_SERVER = '/^(?:npx\s+|pnpm\s+(?:exec\s+)?|yarn\s+)?'
        .'(?:webpack(?:-cli)?\s+serve|webpack-dev-server|vue-cli-service\s+serve|ng\s+serve'
        .'|parcel(?!\s+build\b)|vite(?!\s+build\b))(?:\s[^&|;]*)?$/';

    /** `npm install && webpack serve` is still only the dev server. */
    private const INSTALL_PREFIX = '/^(?:(?:npm\s+(?:install|i|ci)|pnpm\s+(?:install|i)|yarn(?:\s+install)?)'
        .'(?:\s+-[^&|;]*)?\s*&&\s*)+/';

    private const ENV_PREFIX = '/^(?:cross-env\s+)?(?:[A-Za-z_][A-Za-z0-9_]*=\S*\s+)*/';

    /** The key whose `path` webpack writes to. */
    private const OUTPUT = ['output'];

    private const SCRIPT_CALL = '/^(?:npm\s+run|pnpm(?:\s+run)?|yarn(?:\s+run)?)\s+([\w:.-]+)$/';

    /** Any of these means the project has a real server; leave it to Node. */
    private const SERVER_DEPS = [
        'express', 'fastify', 'koa', '@hapi/hapi', 'hapi', 'restify', 'polka', 'micro',
        '@nestjs/core', 'next', 'nuxt', 'hono', 'h3', 'sails', '@adonisjs/core',
        '@feathersjs/feathers', '@remix-run/serve', 'socket.io',
    ];

    public function id(): string
    {
        return 'bundler-spa';
    }

    /**
     * Without a start script, a bundler-build SPA (kiwiirc) has a front page and a compiled TypeScript CLI (bubo-rss)
     * does not; `public/index.html` needs isFile(), as hasFile() reads the root listing by basename.
     */
    public function evaluate(ProjectContext $context): bool
    {
        if ($context->script('build') === '' || $context->hasFile('server.js')) {
            return false;
        }
        foreach (self::SERVER_DEPS as $dep) {
            if ($context->hasDep($dep)) {
                return false;
            }
        }

        $start = $context->script('start');

        if (trim($start) !== '') {
            return self::isDevServerOnly($context, $start);
        }

        return $context->hasFile('index.html') || $context->isFile('public/index.html');
    }

    /** True when $command, following `npm run x` a few levels, only starts a dev server. */
    public static function isDevServerOnly(ProjectContext $context, string $command, int $depth = 0): bool
    {
        $command = trim((string) preg_replace(self::INSTALL_PREFIX, '', trim($command)));
        $command = trim((string) preg_replace(self::ENV_PREFIX, '', $command));
        if ($command === '') {
            return false;
        }
        if ($depth < 3 && preg_match(self::SCRIPT_CALL, $command, $m) === 1 && $context->script($m[1]) !== '') {
            return self::isDevServerOnly($context, $context->script($m[1]), $depth + 1);
        }

        return preg_match(self::DEV_SERVER, $command) === 1;
    }

    /**
     * Where webpack writes, read from webpack.config.* without running it.
     * $default when there is no config or its output path is not a literal.
     */
    public static function outputDir(string $projectDir, string $default = 'dist'): string
    {
        foreach (['webpack.config.js', 'webpack.config.cjs', 'webpack.config.mjs'] as $name) {
            $path = rtrim($projectDir, '/').'/'.$name;
            if (! is_file($path)) {
                continue;
            }
            $dir = self::webpackOutputPath((string) AccountHomeRead::contents($path));
            if ($dir !== null) {
                return NodeRuntime::safeOutputDir($dir, $default);
            }
        }

        return $default;
    }

    /**
     * Read only from the config's own `output.path` for every build ({@see JsConfigText}): `context` and
     * `devServer.static` are paths too, and a commented-out `output` is none.
     */
    private static function webpackOutputPath(string $config): ?string
    {
        $text = JsConfigText::of($config);
        $base = '(?:__dirname|import\.meta\.dirname|process\.cwd\(\))';
        $joined = $text->ownMatches('/\bpath\s*:\s*(?:path\.)?(?:resolve|join)\(\s*'.$base.'\s*,([^()]*)\)/', self::OUTPUT)[0][1] ?? null;
        if ($joined !== null && preg_match('/^\s*(?:[\'"`][^\'"`$]*[\'"`]\s*,?\s*)+$/', $joined) === 1) {
            preg_match_all('/[\'"`]([^\'"`$]*)[\'"`]/', $joined, $parts);

            return self::relative(implode('/', $parts[1]));
        }
        $appended = $text->ownMatches('/\bpath\s*:\s*'.$base.'\s*\+\s*[\'"`]([^\'"`$]+)[\'"`]/', self::OUTPUT)[0][1] ?? null;
        if ($appended !== null) {
            return self::relative($appended);
        }
        $literal = $text->ownMatches('/\bpath\s*:\s*[\'"`]([^\'"`$]+)[\'"`]/', self::OUTPUT)[0][1] ?? null;

        return $literal === null || str_starts_with($literal, '/') ? null : self::relative($literal);
    }

    private static function relative(string $dir): ?string
    {
        $dir = (string) preg_replace('#/+#', '/', trim($dir));
        $dir = rtrim((string) preg_replace('#^(?:/|\./)+#', '', $dir), '/');

        return $dir === '' || $dir === '.' ? null : $dir;
    }
}
