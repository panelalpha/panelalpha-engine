<?php

namespace App\Lib\Deploy\Plan;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Telemetry\DeployReport;
use App\Lib\Deploy\Telemetry\Redactor;
use App\Lib\Deploy\Telemetry\Telemetry;
use Illuminate\Support\Facades\Log;

/**
 * The end of a deploy's plan, as it closes: one log line per correction, a signal per correction of a deploy that
 * serves, so "worked only after corrections" groups apart from "worked as planned", and the block latest.json keeps.
 */
final class PlanSettlement
{
    /** Where latest.json and the deploy-log API keep the block. */
    public const LATEST_KEY = 'plan';

    /** A deploy that serves worked only after its corrections; a failed one reports them on its own report. */
    private const SIGNALLED = [DeployLogger::STATUS_SUCCESS, DeployLogger::STATUS_PARTIAL];

    /**
     * Null when the deploy made no plan, as a restart that prepared nothing.
     *
     * @return ?array{planned: array<string, mixed>, actual: array<string, mixed>, corrections: list<array<string, mixed>>}
     */
    public static function settle(DeployLogger $logger, string $status): ?array
    {
        try {
            $recorded = DeployOutcome::of($logger)?->read();

            return $recorded === null ? null : self::settled($logger, $status, $recorded['planned'], $recorded['actual']);
        } catch (\Throwable $e) {
            Log::debug('Deploy plan not settled: '.$e->getMessage());

            return null;
        }
    }

    /** @return array{planned: array<string, mixed>, actual: array<string, mixed>, corrections: list<array<string, mixed>>} */
    private static function settled(DeployLogger $logger, string $status, DeploySpec $planned, DeploySpec $actual): array
    {
        $corrections = PlanCorrections::between($planned, $actual);
        foreach ($corrections as $correction) {
            $logger->info(PlanCorrections::describe($correction, $planned, $actual));
        }
        if (in_array($status, self::SIGNALLED, true)) {
            self::signal($logger->getUsername(), $corrections, $planned);
        }

        return [
            'planned' => $planned->toArray(),
            'actual' => $actual->toArray(),
            'corrections' => array_map(static fn (PlanCorrection $correction): array => $correction->toArray(), $corrections),
        ];
    }

    /**
     * Grouped by the recipe whose plan was wrong, the kind and planned → actual; a port by where the planned one came
     * from, the detail keeping both numbers.
     *
     * @param  list<PlanCorrection>  $corrections
     */
    private static function signal(string $username, array $corrections, DeploySpec $planned): void
    {
        $recipe = $planned->recipe ?? $planned->strategy;
        $withLog = Telemetry::tier() >= DeployReport::TIER_LOG;
        foreach ($corrections as $correction) {
            $change = self::sent($correction, $correction->planned, $withLog).' → '.self::sent($correction, $correction->actual, $withLog);
            $grouped = $correction->kind === PlanCorrection::PORT ? PlannedPortSource::of($planned).' → '.PlannedPortSource::MOVED : $change;
            Telemetry::signal($username, $correction->signal(), "{$change} (recipe {$recipe})", "{$recipe} {$correction->kind} {$grouped}");
        }
    }

    private static function sent(PlanCorrection $correction, string|int $value, bool $withLog): string
    {
        return $correction->isProjectName($value) && ! $withLog ? Redactor::MASK : (string) $value;
    }
}
