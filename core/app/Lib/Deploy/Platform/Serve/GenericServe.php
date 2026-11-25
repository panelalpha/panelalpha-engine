<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Strategies;

/**
 * A recipe that names no framework: a process it starts as it declares, or a static site from the one folder this build
 * wrote an index.html into, the predicted one first; several are refused by name rather than guessed between.
 */
final class GenericServe implements ServeResolver
{
    public function resolve(BuildOutput $build): ServePlan
    {
        if (($build->decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NGINX) {
            return ServePlan::declared($build->decision, 'the recipe\'s own start command');
        }

        return $this->staticSite($build, self::site($build->decision));
    }

    public static function missingIndexMessage(string $output): string
    {
        return 'Static build finished but '.$output.'/index.html is missing';
    }

    /** @throws \Exception */
    private function staticSite(BuildOutput $build, string $site): ServePlan
    {
        $predicted = ($build->decision['strategy'] ?? null) === Strategies::STATIC ? '.' : $build->predictedOutput();
        if ($predicted === '.') {
            return $this->checkoutItself($build, $site);
        }
        if ($build->wrote($predicted.'/index.html')) {
            return ServePlan::staticSite($build->inCheckout($predicted), "the build wrote {$predicted}/index.html", $site);
        }

        return $this->writtenElsewhere($build, $predicted, $site)
            ?? $this->leftInPlace($build, $predicted, $site)
            ?? throw new \Exception(self::missingIndexMessage($predicted));
    }

    /** @throws \Exception */
    private function checkoutItself(BuildOutput $build, string $site): ServePlan
    {
        if (! $build->has('index.html')) {
            throw new \Exception(self::missingIndexMessage('.'));
        }

        return ServePlan::staticSite($build->inCheckout('.'), 'the checkout has its index.html', $site);
    }

    /** @throws \Exception */
    private function writtenElsewhere(BuildOutput $build, string $predicted, string $site): ?ServePlan
    {
        $written = array_values(array_diff($build->pagesWritten(), [$predicted]));
        if (count($written) > 1) {
            throw new \Exception(self::missingIndexMessage($predicted)
                .'; the build wrote index.html in several directories: '.implode(', ', $written));
        }

        return $written === []
            ? null
            : ServePlan::staticSite($build->inCheckout($written[0]), "the build wrote {$written[0]}/index.html", $site);
    }

    /** A page the build kept rather than wrote, as a copy that preserves times does. */
    private function leftInPlace(BuildOutput $build, string $predicted, string $site): ?ServePlan
    {
        return $build->has($predicted.'/index.html')
            ? ServePlan::staticSite($build->inCheckout($predicted), "{$predicted}/index.html is there, though this build did not write it", $site)
            : null;
    }

    /** @param  array<string, mixed>  $decision */
    private static function site(array $decision): string
    {
        return Strategies::isSiteGenerator((string) ($decision['strategy'] ?? '')) ? ServePlan::SITE_PAGES : ServePlan::SITE_SPA;
    }
}
