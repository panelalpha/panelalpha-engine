<?php

namespace App\Lib\Project;

use App\Exceptions\DeployBusyException;
use App\Exceptions\ProblemException;
use App\Lib\Deploy\Workload\Workload;
use App\Models\Task;
use App\Models\User;
use App\System\Project\Dind\WorkerRoutes;

/**
 * A project set to run as web or as a worker. Its routes follow at the redeploy this queues: a worker gives up its
 * domain and every rule to it, a web project gets its domain back.
 */
class WorkloadChange
{
    public const FIELD = 'workload';

    public function __construct(private readonly ProjectRebuild $rebuild) {}

    /**
     * The redeploy's task; null when nothing deployed runs differently for it, and the setting alone changed.
     *
     * @throws ProblemException when the project cannot run as $workload
     * @throws DeployBusyException while a deploy or a backup runs
     */
    public function apply(User $user, string $workload): ?Task
    {
        self::assertFits($user, $workload);
        if (! self::redeploys($user, $workload)) {
            $this->store($user, $workload);

            return null;
        }

        return $this->rebuild->whileIdle($user, function () use ($user, $workload): Task {
            $this->store($user, $workload);

            return $this->rebuild->queue($user, ProjectRebuild::REBUILD, null, null, null);
        });
    }

    /** @throws ProblemException */
    public static function assertFits(User $user, string $workload): void
    {
        if (! Workload::isValid($workload)) {
            throw ProblemException::one(self::FIELD, 'invalid_workload', 'workload is one of: '.implode(', ', Workload::VALUES).'.');
        }
        if ($workload !== Workload::WORKER) {
            return;
        }
        if ($user->getTemplate() !== 'dind') {
            throw ProblemException::one(self::FIELD, 'worker_needs_container', 'A worker runs in a container project; this project serves PHP over HTTP.');
        }
        try {
            WorkerRoutes::assertNoOtherDomains($user);
        } catch (\InvalidArgumentException $e) {
            throw ProblemException::one(self::FIELD, 'worker_has_domains', $e->getMessage());
        }
    }

    /** Something was deployed, and it ran as the other workload. */
    private static function redeploys(User $user, string $workload): bool
    {
        return $user->getDeployStrategy() !== null && Workload::deployed($user) !== $workload;
    }

    private function store(User $user, string $workload): void
    {
        $user->setWorkload($workload);
        $user->save();
    }
}
