<?php

namespace App\Console\Commands\Users;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\Concerns\SelectsProjects;
use App\Lib\Host\HostCpus;
use App\Lib\Host\ProjectMemory;
use App\Lib\Limits\LimitSelection;
use App\Lib\Limits\ResourceLimit;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\ContainerLimits;
use App\System\Project\Dind;
use App\System\Project\Dind\CpuLimitDeferred;
use App\System\Project\PhpHosting;
use App\System\Project\Runtime;
use App\System\Projects;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class SetLimits extends Command
{
    use ConfirmsChanges;
    use SelectsProjects;

    /** Older spellings still answer, so nothing scripted against them breaks. */
    protected $aliases = ['projects:set-limits', 'users:set-limits'];

    /** The limits a disk quota enforces. */
    private const QUOTA_LIMITS = ['disk_space_limit', 'inodes_limit'];

    protected $signature = '';

    protected $description = 'Set a project\'s resource limits (disk, memory, CPU, bandwidth, inodes, per-feature counts)';

    public function __construct()
    {
        // Built from the same table the values are parsed against, so an added
        // limit cannot be accepted by one and ignored by the other.
        $this->signature = 'project:limit:set'.ProjectOptions::SIGNATURE
            .implode('', array_map(
                static fn (ResourceLimit $l): string => " {--{$l->option}=}",
                ResourceLimit::all()
            ))
            .' {--force : Skip confirmation}';

        parent::__construct();
    }

    public function handle(): int
    {
        // Options are validated before the project is looked up, so a bad
        // value is reported first whatever the name.
        if (! $this->namesProjects()) {
            return 1;
        }

        $selection = LimitSelection::fromOptions($this->options());

        if ($selection->isEmpty()) {
            $this->error('At least one of following options is required: '.LimitSelection::optionListHint());

            return 1;
        }

        foreach (LimitSelection::rejections($this->options()) as $reason) {
            $this->error($reason);

            return 1;
        }

        // Memory is the one limit bounded by the host's RAM.
        if ($selection->has('memory_limit')) {
            $problem = ProjectMemory::problem((int) $selection->all()['memory_limit']);
            if ($problem !== null) {
                $this->error($problem['message']);

                return 1;
            }
        }

        $cpuProblem = $selection->has('cpu_limit')
            ? HostCpus::problem((float) $selection->all()['cpu_limit'], HostCpus::count())
            : null;
        if ($cpuProblem !== null) {
            $this->error($cpuProblem);

            return 1;
        }

        $projects = $this->selectedProjects();
        if ($projects === null) {
            return 1;
        }

        $containerProblem = $this->containerMemoryProblem($projects, $selection);
        if ($containerProblem !== null) {
            $this->error($containerProblem);

            return 1;
        }

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }

        $one = $this->option('project') ? $projects[0] : null;
        $this->warn($one !== null
            ? "Following limits will be set for project `{$one->username}`:"
            : 'Following limits will be set for all ('.count($projects).') projects:');
        // The two headings have always padded their rows differently.
        $this->announce($selection, $one !== null ? 20 : 16);

        return $this->option('force') || $this->confirm('Do you wish to continue?')
            ? $this->apply($projects, $selection)
            : 0;
    }

    /**
     * A container project's account runs its own Docker daemon, so its floor is higher than Docker's.
     *
     * @param  array<User>|Collection<int, User>  $projects
     */
    private function containerMemoryProblem($projects, LimitSelection $selection): ?string
    {
        if (! $selection->has('memory_limit')) {
            return null;
        }
        foreach ($projects as $user) {
            $problem = Projects::isDind($user)
                ? ProjectMemory::problem((int) $selection->all()['memory_limit'], container: true)
                : null;
            if ($problem !== null) {
                return "{$user->username}: {$problem['message']}";
            }
        }

        return null;
    }

    private function announce(LimitSelection $selection, int $width): void
    {
        foreach ($selection->all() as $key => $value) {
            $this->info(str_pad('  '.$key.': ', $width).ResourceLimit::byKey($key)->format($value));
        }
    }

    /**
     * A limit leaves the "after rebuild" notice only when every account took it at once.
     *
     * @param  array<User>|Collection<int, User>  $users
     */
    private function apply($users, LimitSelection $selection): int
    {
        $appliedEverywhere = null;

        foreach ($users as $user) {
            foreach ($selection->all() as $key => $value) {
                $user->setLimit(ResourceLimit::byKey($key), $value);
            }
            $user->save();

            $project = $user->project(app(System::class));
            $applied = [...$this->applyQuota($user, $project, $selection), ...$this->applyLive($user, $project->runtime(), $selection)];
            $appliedEverywhere = $appliedEverywhere === null ? $applied : array_values(array_intersect($appliedEverywhere, $applied));
        }

        $this->info('Limits have been updated.');
        // Only ask for a rebuild when one is still pending for some account;
        // with no accounts at all, none is.
        if (count($users) > 0 && $selection->needsRebuild($appliedEverywhere ?? [])) {
            $this->warn('Changes will take effect after rebuild');
        }

        return 0;
    }

    /**
     * A rebuild of a running account does not set the quota again, so a changed disk or inode limit is applied here,
     * as PUT /projects/{project} does.
     *
     * @return list<string> the keys now in force
     */
    private function applyQuota(User $user, ProjectAggregate $project, LimitSelection $selection): array
    {
        $keys = array_values(array_filter(self::QUOTA_LIMITS, $selection->has(...)));
        if ($keys === []) {
            return [];
        }

        try {
            $applied = $project->configureQuota();
        } catch (\Throwable $e) {
            Log::warning("Disk limit for project {$user->username} is NOT enforced: {$e->getMessage()}");
            $applied = false;
        }
        if (! $applied) {
            $this->warn("  {$user->username}: the disk limit is saved, but this server does not enforce it: setting the disk quota failed, and the engine log says why.");

            return [];
        }
        $this->info("  {$user->username}: disk quota set.");

        return $keys;
    }

    /**
     * A PHP hosting project runs in an account container too, and takes a new memory or CPU limit live the same way.
     * A CPU limit the running account cannot take yet was already explained to the operator, so it does not ask for a
     * rebuild again.
     *
     * @return list<string> the keys now in force
     */
    private function applyLive(User $user, Runtime $runtime, LimitSelection $selection): array
    {
        if (! $runtime instanceof Dind && ! $runtime instanceof PhpHosting) {
            return [];
        }

        $applied = [];
        if ($selection->has('memory_limit')) {
            $runtime->applyMemoryLimit();
            $this->info("  {$user->username}: memory limit applied to the running account.");
            if ($runtime instanceof Dind) {
                $this->warn("  {$user->username}: ".ContainerLimits::APP_MEMORY_AT_NEXT_REBUILD);
            }
            $applied[] = 'memory_limit';
        }
        if ($selection->has('cpu_limit')) {
            try {
                $runtime->applyCpuLimit();
                $this->info("  {$user->username}: CPU limit applied to the account.");
            } catch (CpuLimitDeferred $deferred) {
                $this->warn("  {$user->username}: {$deferred->getMessage()}");
            }
            $applied[] = 'cpu_limit';
        }
        if ($runtime instanceof Dind && ($selection->has('device_read_bps') || $selection->has('device_write_bps'))) {
            $this->warn("  {$user->username}: ".ContainerLimits::DEVICE_LIMITS_KEPT_BY_CONTAINER_PROJECT);
            array_push($applied, 'device_read_bps', 'device_write_bps');
        }

        return $applied;
    }
}
