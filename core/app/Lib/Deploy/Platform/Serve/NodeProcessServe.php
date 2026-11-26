<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\ScriptChain;

/**
 * A Node app no framework resolver knows, started as Railpack starts one: its `start` script, else package.json's `main`,
 * else index.js or index.ts; the file the start runs is checked once the build is done, so a build that did not write it
 * fails naming it instead of a container that never answers. A static recipe whose build wrote the server its `start`
 * script runs is that server.
 */
final class NodeProcessServe
{
    /** What Railpack starts after the `start` script and `main`. */
    private const INDEX_ENTRIES = ['index.js', 'index.ts'];

    /** A server-side rendering build, `vite build --ssr`. */
    private const SSR_BUILD = '/\s--ssr\b/';

    private const START = 'start';

    /** @throws MissingStartFileException naming the file the start command runs, when the build left nothing to start */
    public function resolve(BuildOutput $build): ServePlan
    {
        $start = trim((string) ($build->decision['start_command'] ?? ''));
        $file = NodeEntry::fileRunBy($start, $build->script(...));
        if ($file === null) {
            return ServePlan::declared($build->decision, 'the recipe\'s own start command');
        }
        $found = NodeEntry::foundIn($build, $file);
        if ($found !== null) {
            return ServePlan::declared($build->decision, self::foundReason($build, $found, $start));
        }
        if ($build->script(self::START) !== '') {
            throw new MissingStartFileException(self::missingMessage($file, $start));
        }

        return $this->inRailpackOrder($build)
            ?? throw new MissingStartFileException(self::missingMessage($file, $start)
                .', and neither package.json\'s main nor '.implode(' nor ', self::INDEX_ENTRIES).' is there to start instead');
    }

    /**
     * A static recipe's build that wrote the file its own `start` script runs, or that built for server-side rendering
     * the file that script runs, which is then started instead of served as files; null otherwise.
     */
    public static function serverOfStaticBuild(BuildOutput $build): ?ServePlan
    {
        $start = $build->script(self::START);
        $file = $start === '' ? null : NodeEntry::fileRunBy($start, $build->script(...));
        $found = $file === null ? null : NodeEntry::foundIn($build, $file);
        $reason = $found === null ? null : self::serverReason($build, $found);
        if ($reason === null) {
            return null;
        }
        $manager = (string) ($build->decision['package_manager'] ?? '') ?: 'npm';

        return ServePlan::node($build->inCheckout('.'), JsPackageManager::scriptCommand($manager, self::START), $reason);
    }

    /**
     * Whether a static recipe's build may turn out to be the server its `start` script runs, read before it builds:
     * its dependencies then stay in the application for that server to load.
     */
    public static function mayBeServer(string $appDir): bool
    {
        $package = json_decode((string) AccountHomeRead::contents(rtrim($appDir, '/').'/package.json'), true);
        $scripts = is_array($package) && is_array($package['scripts'] ?? null) ? $package['scripts'] : [];
        $start = is_string($scripts[self::START] ?? null) ? $scripts[self::START] : '';
        $script = static fn (string $name): string => is_string($scripts[$name] ?? null) ? $scripts[$name] : '';

        return $start !== '' && NodeEntry::fileRunBy($start, $script) !== null;
    }

    private static function serverReason(BuildOutput $build, string $found): ?string
    {
        if ($build->wrote($found)) {
            return "the build wrote {$found}, the server its start script runs";
        }

        return ScriptChain::mentions($build->script('build'), self::SSR_BUILD, $build->script(...))
            ? "the build renders on the server (--ssr) for {$found}, which its start script runs"
            : null;
    }

    private function inRailpackOrder(BuildOutput $build): ?ServePlan
    {
        $package = $build->packageJson();
        $main = is_string($package['main'] ?? null) ? NodeEntry::fileRunBy('node '.$package['main'], static fn (): string => '') : null;
        if ($main !== null && ($found = NodeEntry::foundIn($build, $main)) !== null) {
            return ServePlan::started(NodeRuntime::entryPointCommand($found, $package), "package.json's main, {$found}, which the recipe's start does not find");
        }
        foreach (self::INDEX_ENTRIES as $entry) {
            if ($build->has($entry)) {
                return ServePlan::started(NodeRuntime::entryPointCommand($entry, $package), "{$entry}, as neither a start script nor package.json's main names another");
            }
        }

        return null;
    }

    private static function foundReason(BuildOutput $build, string $found, string $start): string
    {
        return $build->wrote($found) ? "the build wrote {$found}, which {$start} runs" : "{$found}, which {$start} runs, is there";
    }

    private static function missingMessage(string $file, string $start): string
    {
        $candidates = NodeEntry::candidates($file);
        $named = $candidates[1] ?? $candidates[0];

        return "Build finished but {$named} is missing, which the start command ({$start}) runs with node";
    }
}
