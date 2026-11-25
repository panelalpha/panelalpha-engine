<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\ScriptChain;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;

/**
 * Nitro (Nuxt, TanStack Start) writes its server to `.output/server` and its public files to `.output/public`;
 * `nuxt generate` writes only the latter. A workspace app's `.output` sits beside its Vite root and is served there.
 */
final class NitroServe extends FrameworkServe
{
    private const OUTPUT = '.output';

    private const PUBLIC_DIR = '.output/public';

    private const GENERATE = '/\b(?:nuxt|nuxi)\s+generate\b/';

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
            ?? $this->keptServer($build)
            ?? throw new \Exception(StandaloneNodeServe::missingEntryMessage());
    }

    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        foreach (StandaloneNodeServe::ENTRIES as $entry) {
            if ($build->wrote($entry)) {
                return self::server($build, '', $entry);
            }
        }
        if ($build->wrote(self::PUBLIC_DIR.'/index.html')) {
            return ServePlan::staticSite($build->inCheckout(self::PUBLIC_DIR), 'the build wrote '.self::PUBLIC_DIR.'/index.html and no server');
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

    /** A server this build did not write but left in place. */
    private function keptServer(BuildOutput $build): ?ServePlan
    {
        foreach (StandaloneNodeServe::ENTRIES as $entry) {
            if ($build->has($entry)) {
                return self::server($build, '', $entry);
            }
        }

        return null;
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
