<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Probes\AstroOutputDir;
use App\Lib\Deploy\Platform\Probes\AstroSsrProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * The Node adapter writes `<outDir>/server/entry.mjs` and the pages to `<outDir>/client`; a static build writes the pages
 * to `<outDir>` itself.
 */
final class AstroServe extends FrameworkServe
{
    private const OUT_DIR = 'dist';

    private const CLIENT = '/client';

    private const DEV_SERVER = '/\bastro\s+(dev|preview)\b/';

    public function predictsStatic(ProjectContext $context, array $decision): bool
    {
        return (new AstroSsrProbe)->evaluate($context) === false;
    }

    public function predictedStaticOutput(ProjectContext $context, array $decision): string
    {
        return AstroOutputDir::outputDir($context->projectDir, self::OUT_DIR);
    }

    public function outputFolders(array $decision, string $appDir): array
    {
        return [self::outDir(AstroOutputDir::outputDir($appDir, self::OUT_DIR)) => []];
    }

    protected function predictedSite(string $appDir): string
    {
        return ServePlan::SITE_PAGES;
    }

    protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan
    {
        $pages = AstroOutputDir::outputDir($build->appDir(), self::OUT_DIR);
        $outDir = self::outDir($pages);
        $entry = $outDir.'/server/entry.mjs';
        if ($build->wrote($entry)) {
            return ServePlan::node($build->inCheckout($outDir), $this->start($build, $entry), "the build wrote {$entry}, a Node server");
        }
        $site = self::firstWrittenSite($build, $pages, $outDir, $outDir.self::CLIENT);

        return $site === null ? null : ServePlan::staticSite($build->inCheckout($site), "the build wrote {$site}/index.html", ServePlan::SITE_PAGES);
    }

    /** The folder the build writes, the pages' own or the one holding their client/ half. */
    private static function outDir(string $pages): string
    {
        return str_ends_with($pages, self::CLIENT) ? substr($pages, 0, -strlen(self::CLIENT)) : $pages;
    }

    /** The project's own start, unless it is Astro's dev server or preview, which serve no build. */
    private function start(BuildOutput $build, string $entry): ?string
    {
        $own = $build->script('start');

        return $own !== '' && preg_match(self::DEV_SERVER, $own) !== 1 ? null : "node ./{$entry}";
    }
}
