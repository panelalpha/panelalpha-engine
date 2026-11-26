<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Probes\SvelteKitOutputDir;
use App\Lib\Deploy\Platform\Probes\SvelteKitStaticAdapterProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/** adapter-node writes `build/index.js`, a server; adapter-static the site's index.html into its `pages` folder. */
final class SvelteKitServe extends FrameworkServe
{
    private const BUILD_DIR = 'build';

    private const NODE_SERVER = 'build/index.js';

    public function predictsStatic(ProjectContext $context, array $decision): bool
    {
        return (new SvelteKitStaticAdapterProbe)->evaluate($context);
    }

    public function predictedStaticOutput(ProjectContext $context, array $decision): string
    {
        return SvelteKitOutputDir::outputDir($context->projectDir, self::BUILD_DIR);
    }

    /** Pages per route unless adapter-static is given a fallback page that routes in the browser. */
    protected function predictedSite(string $appDir): string
    {
        return SvelteKitOutputDir::writesFallback($appDir) === false ? ServePlan::SITE_PAGES : ServePlan::SITE_SPA;
    }

    public function outputFolders(array $decision, string $appDir): array
    {
        return [self::BUILD_DIR => [], SvelteKitOutputDir::outputDir($appDir, self::BUILD_DIR) => []];
    }

    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        if ($build->wrote(self::NODE_SERVER)) {
            return ServePlan::node($build->inCheckout(self::BUILD_DIR), null, 'the build wrote '.self::NODE_SERVER.', a Node server');
        }
        $site = self::firstWrittenSite($build, SvelteKitOutputDir::outputDir($build->appDir(), self::BUILD_DIR), self::BUILD_DIR);

        return $site === null ? null : self::prerenderedSite($build, $site, "the build wrote {$site}/index.html");
    }
}
