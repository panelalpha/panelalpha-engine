<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Strategies;

/**
 * A recipe that names no framework: a process it starts as it declares, or a static site from the one folder this build
 * wrote an index.html into, the predicted one first; several are refused by name rather than guessed between.
 */
final class GenericServe implements ServeResolver
{
    /** What a site generator keeps of its output elsewhere, which is stale without it: Gatsby's `.cache` describes `public/`. */
    private const OUTPUT_STATE = ['gatsby' => ['.cache']];

    public function resolve(BuildOutput $build): ServePlan
    {
        $decision = $build->decision;
        if (($decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NGINX) {
            return HostRunProject::isNode(is_string($decision['strategy'] ?? null) ? $decision['strategy'] : null)
                ? (new NodeProcessServe)->resolve($build)
                : ServePlan::declared($decision, 'the recipe\'s own start command');
        }

        return NodeProcessServe::serverOfStaticBuild($build) ?? $this->staticSite($build, self::site($decision));
    }

    /** A process as the recipe declares it; a static site in the folder looked at first, as the recipe's kind of site. */
    public function predict(array $decision, string $appDir): ServePlan
    {
        if (($decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NGINX) {
            return ServePlan::declared($decision, ServePlan::PREDICTED);
        }
        $folder = ($decision['strategy'] ?? null) === Strategies::STATIC ? '.' : self::firstExpectedFolder($appDir, $decision);

        return ServePlan::predictedSite($decision, $folder, self::site($decision));
    }

    /** A static site's predicted folder, and what describes it; a process's output is left to the build that wrote it. */
    public function outputFolders(array $decision, string $appDir): array
    {
        $predicted = NodeRuntime::safeOutputDir($decision['output_directory'] ?? null);
        if (($decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NGINX
            || ($decision['strategy'] ?? null) === Strategies::STATIC || $predicted === '.') {
            return [];
        }
        $state = self::OUTPUT_STATE[(string) ($decision['strategy'] ?? '')] ?? [];

        return array_fill_keys([$predicted, ...$state], []);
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
        $expected = self::expectedFolders($build->appDir(), $predicted);
        foreach ($expected as $dir => $why) {
            if ($build->wrote($dir.'/index.html')) {
                return ServePlan::staticSite($build->inCheckout($dir), "the build wrote {$dir}/index.html{$why}", $site);
            }
        }

        return $this->writtenElsewhere($build, array_map(strval(...), array_keys($expected)), $predicted, $site)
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

    /**
     * The folder another platform's settings name, then detection's, each with why it is looked at.
     *
     * @return array<string, string>
     */
    private static function expectedFolders(string $appDir, string $predicted): array
    {
        $setting = PlatformOutputSetting::read($appDir);
        $expected = $setting === null ? [] : [$setting->directory => ', '.$setting->describe()];

        return $expected + [$predicted => ''];
    }

    /** @param  array<string, mixed>  $decision */
    private static function firstExpectedFolder(string $appDir, array $decision): string
    {
        $predicted = NodeRuntime::safeOutputDir($decision['output_directory'] ?? null, BuildOutput::PREDICTED_FALLBACK);

        return (string) array_key_first(self::expectedFolders($appDir, $predicted));
    }

    /**
     * @param  list<string>  $expected
     *
     * @throws \Exception
     */
    private function writtenElsewhere(BuildOutput $build, array $expected, string $predicted, string $site): ?ServePlan
    {
        $written = array_values(array_diff($build->pagesWritten(), $expected));
        if (count($written) > 1) {
            throw new \Exception(self::missingIndexMessage($predicted)
                .'; the build wrote index.html in several directories: '.implode(', ', $written));
        }

        return $written === []
            ? null
            : ServePlan::staticSite($build->inCheckout($written[0]), "the build wrote {$written[0]}/index.html", $site);
    }

    /** @param  array<string, mixed>  $decision */
    private static function site(array $decision): string
    {
        return Strategies::isSiteGenerator((string) ($decision['strategy'] ?? '')) ? ServePlan::SITE_PAGES : ServePlan::SITE_SPA;
    }
}
