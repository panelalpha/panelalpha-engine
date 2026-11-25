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

    private const SPA_FALLBACK = '200.html';

    public function predictsStatic(ProjectContext $context, array $decision): bool
    {
        return (new SvelteKitStaticAdapterProbe)->evaluate($context);
    }

    public function predictedStaticOutput(ProjectContext $context, array $decision): string
    {
        return SvelteKitOutputDir::outputDir($context->projectDir, self::BUILD_DIR);
    }

    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        if ($build->wrote(self::NODE_SERVER)) {
            return ServePlan::node($build->inCheckout(self::BUILD_DIR), null, 'the build wrote '.self::NODE_SERVER.', a Node server');
        }
        $site = self::firstWrittenSite($build, SvelteKitOutputDir::outputDir($build->appDir(), self::BUILD_DIR), self::BUILD_DIR);

        return $site === null ? null : self::site($build, $site);
    }

    /** Prerendered routes are pages of their own, unless a `200.html` fallback routes in the browser. */
    private static function site(BuildOutput $build, string $site): ServePlan
    {
        if ($build->wrotePagesBesideIndex($site) && ! $build->wrote($site.'/'.self::SPA_FALLBACK)) {
            return ServePlan::staticSite($build->inCheckout($site), "the build wrote {$site}/index.html and a page per route", ServePlan::SITE_PAGES);
        }

        return ServePlan::staticSite($build->inCheckout($site), "the build wrote {$site}/index.html");
    }
}
