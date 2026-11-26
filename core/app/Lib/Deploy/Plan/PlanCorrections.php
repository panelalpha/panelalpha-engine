<?php

namespace App\Lib\Deploy\Plan;

use App\Lib\Deploy\Platform\PlatformManifest;

/**
 * Where a deploy's outcome departs from its plan, one {@see PlanCorrection} per field. A field the plan said nothing
 * about, or the outcome nothing about, is no correction: a static plan names no start command to be wrong about.
 */
final class PlanCorrections
{
    /** @return list<PlanCorrection> */
    public static function between(DeploySpec $planned, DeploySpec $actual): array
    {
        $pairs = [
            PlanCorrection::RECIPE => [$planned->recipe, $actual->recipe],
            PlanCorrection::PACKAGE_MANAGER => [$planned->packageManager, $actual->packageManager],
            PlanCorrection::BUILD_PATH => [$planned->buildPath, $actual->buildPath],
            PlanCorrection::SERVE_MODE => [$planned->serveMode, $actual->serveMode],
            PlanCorrection::OUTPUT_DIR => [$planned->outputDir, $actual->outputDir],
            PlanCorrection::START_COMMAND => [$planned->startCommand, $actual->startCommand],
            PlanCorrection::PORT => [$planned->port, $actual->port],
        ];
        $corrections = [];
        foreach ($pairs as $kind => [$was, $is]) {
            if ($was !== null && $is !== null && $was !== $is) {
                $corrections[] = new PlanCorrection($kind, $was, $is);
            }
        }

        return $corrections;
    }

    /** The deploy log's line for $correction, read with both sides of the plan. */
    public static function describe(PlanCorrection $correction, DeploySpec $planned, DeploySpec $actual): string
    {
        return match ($correction->kind) {
            PlanCorrection::SERVE_MODE => 'Plan said '.self::plannedServing($planned).', the build wrote '.self::actualServing($actual),
            PlanCorrection::OUTPUT_DIR => "Plan said output {$correction->planned}/, the build wrote {$correction->actual}/",
            PlanCorrection::START_COMMAND => "Plan said start with {$correction->planned}, running {$correction->actual} instead",
            PlanCorrection::PORT => "Plan said port {$correction->planned}, the application listens on {$correction->actual}",
            PlanCorrection::RECIPE => "Plan said recipe {$correction->planned}, deployed with {$correction->actual} after it failed",
            PlanCorrection::PACKAGE_MANAGER => "Plan said install with {$correction->planned}, installed with {$correction->actual}",
            default => 'Plan said '.self::buildPath((string) $correction->planned).', '.self::builtBy((string) $correction->actual).' instead',
        };
    }

    private static function plannedServing(DeploySpec $spec): string
    {
        return match ($spec->serveMode) {
            DeploySpec::SERVE_STATIC => 'static '.self::folder($spec),
            DeploySpec::SERVE_SPA => 'a single-page app in '.self::folder($spec),
            default => self::server($spec).($spec->startCommand === null ? '' : ' running '.$spec->startCommand),
        };
    }

    private static function actualServing(DeploySpec $spec): string
    {
        return match ($spec->serveMode) {
            DeploySpec::SERVE_STATIC => 'static pages: serving '.self::folder($spec),
            DeploySpec::SERVE_SPA => 'a single-page app: serving '.self::folder($spec),
            default => self::server($spec).($spec->startCommand === null ? '' : ': running '.$spec->startCommand),
        };
    }

    private static function server(DeploySpec $spec): string
    {
        return $spec->runtime === PlatformManifest::RUNTIME_NODE ? 'a Node server' : 'a server';
    }

    private static function folder(DeploySpec $spec): string
    {
        return ($spec->outputDir ?? '.').'/';
    }

    private static function buildPath(string $path): string
    {
        return match ($path) {
            DeploySpec::BUILD_HOST => 'a build on the host',
            DeploySpec::BUILD_IMAGE => 'an image build',
            default => 'no build',
        };
    }

    private static function builtBy(string $path): string
    {
        return match ($path) {
            DeploySpec::BUILD_HOST => 'built on the host',
            DeploySpec::BUILD_IMAGE => 'built an image',
            default => 'built nothing',
        };
    }
}
