<?php

namespace App\Lib\Deploy\Workload;

use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Compose\OneShotServices;

/**
 * What a deploy runs the project as: the project's own setting, else its app config's `workload:`, else web. A compose
 * project whose every long-running service its app config marks a worker is a worker project too.
 */
final class WorkloadDecision
{
    /**
     * @param  list<string>  $services  run as workers: judged by their process, never routed or probed
     * @param  list<string>  $unknown  marked in the app config, but not services of the compose file
     */
    private function __construct(
        public readonly string $workload,
        public readonly array $services,
        public readonly array $unknown,
    ) {}

    /**
     * @param  ?array<string, mixed>  $compose  the repository's compose file; null when the engine writes the project's
     */
    public static function resolve(?string $setting, ?AppWorkload $declared, ?array $compose): self
    {
        $asked = $setting ?? $declared?->workload;
        $marked = $declared?->workerServices() ?? [];

        return $compose === null
            ? self::ofGenerated($asked, $marked)
            : self::ofCompose($asked, self::withLabelled($marked, $declared->services ?? [], $compose), $compose);
    }

    /**
     * $marked and the services a compose label marks a worker that the app config says nothing of: it wins where both do.
     *
     * @param  list<string>  $marked
     * @param  array<string, string>  $declared  the app config's services, each with its workload
     * @param  array<string, mixed>  $compose
     * @return list<string>
     */
    private static function withLabelled(array $marked, array $declared, array $compose): array
    {
        $labelled = array_diff_key(WorkloadLabel::services($compose), $declared);
        $workers = array_keys(array_filter($labelled, static fn (string $workload): bool => $workload === Workload::WORKER));

        return array_values(array_unique([...$marked, ...array_map('strval', $workers)]));
    }

    public function isWorker(): bool
    {
        return $this->workload === Workload::WORKER;
    }

    /** @return array<string, mixed> the deploy snapshot's workload fields */
    public function snapshot(): array
    {
        return [Workload::DETAIL => $this->workload, Workload::DETAIL_SERVICES => $this->services];
    }

    /** @param  list<string>  $marked */
    private static function ofGenerated(?string $asked, array $marked): self
    {
        $app = GeneratedCompose::APP_SERVICE;
        $worker = ($asked ?? (in_array($app, $marked, true) ? Workload::WORKER : Workload::WEB)) === Workload::WORKER;

        return new self(
            $worker ? Workload::WORKER : Workload::WEB,
            $worker ? [$app] : [],
            array_values(array_diff($marked, [$app])),
        );
    }

    /**
     * @param  list<string>  $marked
     * @param  array<string, mixed>  $compose
     */
    private static function ofCompose(?string $asked, array $marked, array $compose): self
    {
        $names = array_map('strval', array_keys(is_array($compose['services'] ?? null) ? $compose['services'] : []));
        $longRunning = self::longRunning($compose);
        $markedRunning = array_values(array_intersect($longRunning, $marked));
        $everyOneMarked = $longRunning !== [] && count($markedRunning) === count($longRunning);
        $worker = ($asked ?? ($everyOneMarked ? Workload::WORKER : Workload::WEB)) === Workload::WORKER;

        return new self(
            $worker ? Workload::WORKER : Workload::WEB,
            $worker ? $longRunning : $markedRunning,
            array_values(array_diff($marked, $names)),
        );
    }

    /**
     * The services meant to keep running: not a one-shot, not `restart: "no"`, not behind a profile.
     *
     * @param  array<string, mixed>  $compose
     * @return list<string>
     */
    private static function longRunning(array $compose): array
    {
        $oneShots = OneShotServices::in($compose);
        $names = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            if (is_array($service) && ! in_array((string) $name, $oneShots, true) && ! self::optedOut($service)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /** @param  array<string, mixed>  $service */
    private static function optedOut(array $service): bool
    {
        $restart = $service['restart'] ?? null;

        return ! empty($service['profiles'])
            || $restart === false
            || (is_string($restart) && strtolower(trim($restart)) === 'no');
    }
}
