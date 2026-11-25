<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * A framework that builds either a static site or a Node server from the same commands: detection predicts which from its
 * config, for the inspection and the build's commands, and the build's own files settle it.
 */
abstract class FrameworkServe implements ServeResolver
{
    private const SPA_FALLBACK = '200.html';

    /**
     * Whether detection expects a static site, before anything is built.
     *
     * @param  array<string, mixed>  $decision
     */
    abstract public function predictsStatic(ProjectContext $context, array $decision): bool;

    /**
     * Where detection expects that static site, relative to the project.
     *
     * @param  array<string, mixed>  $decision
     */
    abstract public function predictedStaticOutput(ProjectContext $context, array $decision): string;

    /** The plan what the build wrote calls for; null when it wrote nothing this framework is known to write. */
    abstract protected function fromWhatWasBuilt(BuildOutput $build): ?ServePlan;

    /** Without evidence the prediction stands, as {@see GenericServe} serves it. */
    public function resolve(BuildOutput $build): ServePlan
    {
        return $this->fromWhatWasBuilt($build) ?? (new GenericServe)->resolve($build);
    }

    /** The first of $pages, folders relative to the application's directory, the build wrote an index.html into. */
    protected static function firstWrittenSite(BuildOutput $build, string ...$pages): ?string
    {
        foreach (array_unique($pages) as $dir) {
            if ($dir !== '' && $build->wrote($dir.'/index.html')) {
                return $dir;
            }
        }

        return null;
    }

    /** $dir as a site: prerendered routes are pages of their own, unless a `200.html` fallback routes in the browser. */
    protected static function prerenderedSite(BuildOutput $build, string $dir, string $reason): ServePlan
    {
        if ($build->wrotePagesBesideIndex($dir) && ! $build->wrote($dir.'/'.self::SPA_FALLBACK)) {
            return ServePlan::staticSite($build->inCheckout($dir), "{$reason}, with a page per route", ServePlan::SITE_PAGES);
        }

        return ServePlan::staticSite($build->inCheckout($dir), $reason);
    }
}
