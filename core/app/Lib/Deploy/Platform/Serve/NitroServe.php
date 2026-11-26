<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Probes\JsConfigText;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\ScriptChain;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;

/**
 * Nitro (Nuxt, TanStack Start) writes its server to `.output/server` and its public files to `.output/public`;
 * `nuxt generate` and Nuxt's static preset write only the latter, with a `200.html` fallback whether `ssr` is on or off,
 * and `.output/nitro.json` records which preset built it. A workspace app's `.output` sits beside its Vite root and is
 * served there.
 */
final class NitroServe extends FrameworkServe
{
    private const OUTPUT = '.output';

    /** Where Nuxt 2 generates and a Vite-built server ({@see StandaloneNodeServe::ENTRIES}) writes. */
    private const LEGACY_OUTPUT = 'dist';

    private const PUBLIC_DIR = '.output/public';

    private const GENERATE = '/\b(?:nuxt|nuxi)\s+generate\b/';

    /** What Nitro built, as Nuxt 4.7 with nitropack 2.14 writes it: `preset`, and `commands.preview` relative to `.output`. */
    private const RECORD = '.output/nitro.json';

    private const STATIC_PRESET = 'static';

    private const NODE_PREVIEW = '~\Anode\s+(?:\./)?(server/[\w./-]+\.m?js)\z~';

    private const NUXT_CONFIG = 'nuxt.config';

    private const CONFIGURED_STATIC_PRESET = '/\bpreset\s*:\s*[\'"]static[\'"]/';

    public function predictsStatic(ProjectContext $context, array $decision): bool
    {
        $build = $context->script('build');

        return $build !== '' && ScriptChain::mentions($build, self::GENERATE, $context->script(...));
    }

    public function predictedStaticOutput(ProjectContext $context, array $decision): string
    {
        return self::PUBLIC_DIR;
    }

    /** @throws \Exception when the build wrote neither a server nor a generated site */
    public function resolve(BuildOutput $build): ServePlan
    {
        return $this->fromWhatWasBuilt($build)
            ?? throw new \Exception(StandaloneNodeServe::missingEntryMessage());
    }

    /** `nitro.preset: 'static'` in nuxt.config builds the site `nuxt generate` does, whatever the build command. */
    protected function configuredServing(array $decision, string $appDir): ?ServePlan
    {
        $config = ProjectContext::firstConfigContents($appDir, self::NUXT_CONFIG);
        if ($config === null || JsConfigText::of($config)->ownMatches(self::CONFIGURED_STATIC_PRESET, ['nitro']) === []) {
            return null;
        }

        return ServePlan::predictedSite($decision, self::PUBLIC_DIR, $this->predictedSite($appDir));
    }

    public function outputFolders(array $decision, string $appDir): array
    {
        return [self::OUTPUT => [], self::LEGACY_OUTPUT => []];
    }

    /** The build's own `.output/nitro.json` first, then the files it wrote. */
    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        return $this->recorded($build) ?? $this->written($build);
    }

    /**
     * The preset Nitro recorded: `static` wrote only the public files; a Node preset's `preview` runs the server it
     * wrote. Null when nothing is recorded or the files do not bear it out.
     */
    private function recorded(BuildOutput $build): ?ServePlan
    {
        $record = $build->record(self::RECORD);
        $preset = is_string($record['preset'] ?? null) ? $record['preset'] : null;
        if ($preset === null) {
            return null;
        }
        if ($preset === self::STATIC_PRESET) {
            return $build->wrote(self::PUBLIC_DIR.'/index.html')
                ? self::prerenderedSite($build, self::PUBLIC_DIR, 'the build recorded the static preset in '.self::RECORD)
                : null;
        }
        $entry = self::previewedEntry($record);

        return $entry !== null && $build->wrote($entry)
            ? ServePlan::node($build->inCheckout(self::OUTPUT), null, "the build recorded the {$preset} preset in ".self::RECORD.", whose server is {$entry}")
            : null;
    }

    /**
     * The server `commands.preview` runs, `node server/index.mjs`, below `.output`.
     *
     * @param  array<string, mixed>  $record
     */
    private static function previewedEntry(array $record): ?string
    {
        $preview = is_array($record['commands'] ?? null) ? ($record['commands']['preview'] ?? null) : null;
        if (! is_string($preview) || preg_match(self::NODE_PREVIEW, trim($preview), $matches) !== 1) {
            return null;
        }
        $entry = BuildOutput::recordedFolder($matches[1]);

        return $entry === null || $entry === '' ? null : self::OUTPUT.'/'.$entry;
    }

    private function written(BuildOutput $build): ?ServePlan
    {
        foreach (StandaloneNodeServe::ENTRIES as $entry) {
            if ($build->wrote($entry)) {
                return self::server($build, '', $entry);
            }
        }
        if ($build->wrote(self::PUBLIC_DIR.'/index.html')) {
            return self::prerenderedSite($build, self::PUBLIC_DIR, 'the build wrote '.self::PUBLIC_DIR.'/index.html and no server');
        }

        return $this->workspaceServer($build);
    }

    /** @throws \Exception when several workspace apps built one */
    private function workspaceServer(BuildOutput $build): ?ServePlan
    {
        $outputs = array_values(array_filter(
            $build->nitroOutputs(),
            static fn (string $output): bool => $build->wrote($output.'/server/index.mjs')
        ));
        if (count($outputs) > 1) {
            throw new \Exception(StandaloneNodeServe::missingEntryMessage().'; several workspace apps built one: '.implode(', ', $outputs));
        }

        return $outputs === [] ? null : self::server($build, dirname($outputs[0]), self::OUTPUT.'/server/index.mjs');
    }

    /** $entry relative to $dir, the app's folder; served from the output folder holding it, `.output` or `dist`. */
    private static function server(BuildOutput $build, string $dir, string $entry): ServePlan
    {
        $output = (string) strstr($entry, '/', true);

        return ServePlan::node(
            $build->inCheckout(BuildOutput::under($dir, $output)),
            null,
            'the build wrote '.BuildOutput::under($dir, $entry).', a Nitro server'
        );
    }
}
