<?php

namespace App\Lib\Deploy\Plan;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Workload\Workload;

/**
 * Where a deploy's outcome departs from its plan, one {@see PlanCorrection} per field. A field the plan said nothing
 * about, or the outcome nothing about, is no correction, unless it was served another way: a site that ran as a server
 * corrects the start command from {@see PlanCorrection::NONE}, and a server built as a site its folder. A worker serves
 * nothing, so how a deploy serves and on which port is compared only when both sides serve.
 */
final class PlanCorrections
{
    /** The fields only one way of serving names: a folder of files or a command. */
    private const SERVING_FIELDS = [PlanCorrection::OUTPUT_DIR, PlanCorrection::START_COMMAND];

    /** The fields only a project that serves has. */
    private const SERVED_FIELDS = [PlanCorrection::SERVE_MODE, PlanCorrection::OUTPUT_DIR, PlanCorrection::PORT];

    /** @return list<PlanCorrection> */
    public static function between(DeploySpec $planned, DeploySpec $actual): array
    {
        $pairs = [
            PlanCorrection::WORKLOAD => [$planned->workload, $actual->workload],
            PlanCorrection::RECIPE => [$planned->recipe, $actual->recipe],
            PlanCorrection::PACKAGE_MANAGER => [$planned->packageManager, $actual->packageManager],
            PlanCorrection::BUILD_PATH => [$planned->buildPath, $actual->buildPath],
            PlanCorrection::SERVE_MODE => [$planned->serveMode, $actual->serveMode],
            PlanCorrection::OUTPUT_DIR => [$planned->outputDir, $actual->outputDir],
            PlanCorrection::START_COMMAND => [$planned->startCommand, $actual->startCommand],
            PlanCorrection::PORT => [$planned->port, $actual->port],
        ];
        if ($planned->isWorker() || $actual->isWorker()) {
            $pairs = array_diff_key($pairs, array_flip(self::SERVED_FIELDS));
        }
        $servedOtherwise = $planned->serveMode !== $actual->serveMode;
        $corrections = [];
        foreach ($pairs as $kind => [$was, $is]) {
            if ($was === null && $servedOtherwise && in_array($kind, self::SERVING_FIELDS, true)) {
                $was = PlanCorrection::NONE;
            }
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
            PlanCorrection::OUTPUT_DIR => $correction->planned === PlanCorrection::NONE
                ? "Plan said no folder to serve, the build wrote {$correction->actual}/"
                : "Plan said output {$correction->planned}/, the build wrote {$correction->actual}/",
            PlanCorrection::START_COMMAND => $correction->planned === PlanCorrection::NONE
                ? "Plan said no process to start, running {$correction->actual} instead"
                : "Plan said start with {$correction->planned}, running {$correction->actual} instead",
            PlanCorrection::PORT => "Plan said port {$correction->planned}, the application listens on {$correction->actual}",
            PlanCorrection::RECIPE => "Plan said recipe {$correction->planned}, deployed with {$correction->actual} after it failed",
            PlanCorrection::PACKAGE_MANAGER => "Plan said install with {$correction->planned}, installed with {$correction->actual}",
            PlanCorrection::WORKLOAD => 'Plan said run as '.self::workload((string) $correction->planned).', the previous version runs again as '
                .self::workload((string) $correction->actual),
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

    private static function workload(string $workload): string
    {
        return $workload === Workload::WORKER ? 'a worker' : 'a web project';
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
