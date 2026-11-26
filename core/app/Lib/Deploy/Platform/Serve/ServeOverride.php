<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Models\User;

/**
 * How a project says its host build is served, short of a recipe of its own: `serve` (`static`, a site of pages; `spa`,
 * every path answered with index.html; `server`, the app's start command) and `output_directory`, the folder its files
 * are in. Its app config sets them, and the project's `serve` and `output-directory` settings win over that. What the
 * build wrote still has to bear them out.
 */
final class ServeOverride
{
    /** The decision key, and the manifest's and the setting's. */
    public const KEY = 'serve';

    /** The decision and manifest key of the folder, and the detail its setting is stored in. */
    public const OUTPUT_KEY = 'output_directory';

    public const STATIC = 'static';

    public const SPA = 'spa';

    public const SERVER = 'server';

    /** @var list<string> */
    public const VALUES = [self::STATIC, self::SPA, self::SERVER];

    private const START = 'start';

    /**
     * $decision with the project's own settings over its app config's.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public static function withSettingsOf(User $project, array $decision): array
    {
        $details = $project->getDetails();
        foreach ([self::KEY, self::OUTPUT_KEY] as $key) {
            if (is_string($details[$key] ?? null) && $details[$key] !== '') {
                $decision[$key] = $details[$key];
            }
        }

        return $decision;
    }

    /**
     * Whether $decision is to be run as a server whatever its build writes.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function servesAServer(array $decision): bool
    {
        return ($decision[self::KEY] ?? null) === self::SERVER;
    }

    /**
     * What $resolver decides from the build, unless the project says otherwise: the one place a host build's serving is
     * final. A setting stands even where the resolver found nothing it could serve.
     *
     * @throws \Exception when the build left nothing to serve the way the project says
     */
    public static function finalPlan(ServeResolver $resolver, BuildOutput $build): ServePlan
    {
        $serve = $build->decision[self::KEY] ?? null;
        if (! in_array($serve, self::VALUES, true)) {
            return $resolver->resolve($build);
        }
        try {
            $decided = $resolver->resolve($build);
        } catch (\Exception) {
            $decided = null;
        }

        return match ($serve) {
            self::STATIC => self::files($decided, $build, ServePlan::SITE_PAGES),
            self::SPA => self::files($decided, $build, ServePlan::SITE_SPA),
            default => self::server($decided, $build),
        };
    }

    /**
     * What the plan says before the build, read as {@see finalPlan()} reads the build: the project's setting over what
     * $resolver predicts.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function predictedPlan(ServeResolver $resolver, array $decision, string $appDir): ServePlan
    {
        $predicted = $resolver->predict($decision, $appDir);

        return match ($decision[self::KEY] ?? null) {
            self::STATIC => ServePlan::predictedSite($decision, self::folder($decision), ServePlan::SITE_PAGES),
            self::SPA => ServePlan::predictedSite($decision, self::folder($decision), ServePlan::SITE_SPA),
            self::SERVER => $predicted->isStatic() ? self::predictedServer($decision, $appDir) : $predicted,
            default => $predicted,
        };
    }

    /** @param  array<string, mixed>  $decision */
    private static function predictedServer(array $decision, string $appDir): ServePlan
    {
        $start = self::startCommand($decision, BuildOutput::scriptIn($appDir, self::START));

        return ServePlan::node(BuildOutput::checkoutPath(AppRoot::relative($decision), '.'), $start, ServePlan::PREDICTED);
    }

    /** @throws \Exception */
    private static function files(?ServePlan $decided, BuildOutput $build, string $site): ServePlan
    {
        $folder = self::folder($build->decision);
        $reason = 'the project\'s serve setting is '.$build->decision[self::KEY];
        if ($build->has(BuildOutput::under($folder, 'index.html'))) {
            return ServePlan::staticSite($build->inCheckout($folder), "{$reason}, from {$folder}/", $site);
        }
        if ($decided !== null && $decided->isStatic() && $decided->root !== null) {
            $site = $site === ServePlan::SITE_PAGES && $decided->site !== ServePlan::SITE_SPA ? $decided->site : $site;

            return $site === $decided->site
                ? $decided->because("{$reason}; {$decided->reason}")
                : ServePlan::staticSite($decided->root, "{$reason}; {$decided->reason}", $site, $decided->basePath);
        }

        throw new \Exception("serve is {$build->decision[self::KEY]}, but {$folder}/index.html is missing: "
            .'set output-directory to the folder the build writes its pages to');
    }

    /** @throws \Exception */
    private static function server(?ServePlan $decided, BuildOutput $build): ServePlan
    {
        $reason = 'the project\'s serve setting is server';
        if ($decided !== null && ! $decided->isStatic()) {
            return $decided->because("{$reason}; {$decided->reason}");
        }
        $start = self::startCommand($build->decision, $build->script(self::START));
        if ($start === null) {
            throw new \Exception('serve is server, but the project has no start command: add a start script to package.json');
        }

        return ServePlan::node($build->inCheckout('.'), $start, $reason);
    }

    /** @param  array<string, mixed>  $decision */
    private static function folder(array $decision): string
    {
        return NodeRuntime::safeOutputDir($decision[self::OUTPUT_KEY] ?? null, '.');
    }

    /** @param  array<string, mixed>  $decision */
    private static function startCommand(array $decision, string $startScript): ?string
    {
        $start = trim((string) ($decision[ServePlan::SERVER_START_KEY] ?? $decision['start_command'] ?? ''));
        if ($start !== '') {
            return $start;
        }
        $manager = (string) ($decision['package_manager'] ?? '') ?: 'npm';

        return $startScript === '' ? null : JsPackageManager::scriptCommand($manager, self::START);
    }
}
