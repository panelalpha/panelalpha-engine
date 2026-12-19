<?php

namespace App\Lib\Project;

use App\Jobs\ApplyEnvVars;
use App\Jobs\ApplyOperatorImage;
use App\Jobs\CopyProject;
use App\Jobs\CreateStaging;
use App\Jobs\DeployProject;
use App\Jobs\FillFromStored;
use App\Jobs\FillProject;
use App\Jobs\PushState;
use App\Jobs\RebuildProject;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Jobs\RestoreStoredInto;
use App\Lib\Host\ProjectStats;
use App\Models\Domain;
use App\Models\Task;
use App\Models\Tunnel;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a project's `app` and `usage` blocks read from the database, loaded for
 * a whole list at once: one query per table, however many projects it holds.
 */
final class ProjectListFacts
{
    /**
     * @param  array<string, true>  $usernames  the projects loaded
     * @param  array<string, true>  $queuedDeploys  projects with a deploy task not finished yet
     * @param  array<int, Collection<int, Tunnel>>  $tunnels  by user id, oldest first
     * @param  array<int, Domain>  $mainDomains  by user id
     * @param  array<string, array{cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int, sampled_at: string}>  $usage  by username
     * @param  array<string, array{status: string, finished_at: ?int}>  $deploys  latest deploy by username
     * @param  ?Carbon  $listedAt  the newest recent sample that saw every running container
     * @param  array<string, list<?string>>  $containers  by username: the compose service of each container its latest sample saw inside it
     * @param  array<string, Carbon>  $containersSeen  by username: when a container inside it was last sampled
     * @param  array<string, int>  $deployTasksFinished  when the last deploy task completed, by username: a PHP hosting
     *                                                   deploy keeps no deploy log, so $deploys has no finished_at for it
     */
    private function __construct(
        private readonly array $usernames,
        private readonly array $queuedDeploys,
        private readonly array $tunnels,
        private readonly array $mainDomains,
        private readonly array $usage,
        private readonly array $deploys,
        private readonly ?Carbon $listedAt,
        private readonly array $containers = [],
        private readonly array $containersSeen = [],
        private readonly array $deployTasksFinished = [],
    ) {}

    /**
     * Projects not saved yet have nothing stored, so they cost no query.
     *
     * @param  iterable<User>  $users
     */
    public static function load(iterable $users): self
    {
        $saved = collect($users)->filter(static fn (User $user): bool => $user->exists)->keyBy('id');
        if ($saved->isEmpty()) {
            return new self([], [], [], [], [], [], null);
        }
        $usernames = $saved->map(static fn (User $user): string => (string) $user->username)->values()->all();
        $usage = ProjectStats::latestOf($usernames);

        return new self(
            array_fill_keys($usernames, true),
            self::queuedDeploys($usernames),
            self::tunnels($saved->keys()->all()),
            self::mainDomains($saved),
            $usage,
            ProjectDeployState::of($usernames),
            ProjectStats::listedAt(),
            ProjectStats::containersAtLatest($usage),
            ProjectStats::containersLastSeen($usernames),
            self::deployTasksFinished($usernames),
        );
    }

    public function covers(User $user): bool
    {
        return isset($this->usernames[(string) $user->username]);
    }

    /** Queued and not started yet, or started and not finished. */
    public function isDeploying(User $user): bool
    {
        return isset($this->queuedDeploys[(string) $user->username]) || ProjectDeployState::isRunning($this->deployOf($user));
    }

    public function lastDeployStatus(User $user): ?string
    {
        return $this->deployOf($user)['status'] ?? null;
    }

    /**
     * Null when no recent sample saw every running container, or the last deploy finished after it: the container it
     * started has not been sampled yet.
     */
    public function isRunning(User $user): ?bool
    {
        if ($this->listedAt === null) {
            return null;
        }
        $finishedAt = max($this->deployOf($user)['finished_at'] ?? 0, $this->deployTasksFinished[(string) $user->username] ?? 0);
        if ($finishedAt > $this->listedAt->getTimestamp()) {
            return null;
        }
        $sampledAt = $this->usageOf($user)['sampled_at'] ?? null;

        return $sampledAt !== null && Carbon::parse($sampledAt)->greaterThanOrEqualTo($this->listedAt);
    }

    /**
     * Whether the latest sample of a running account saw its application inside it: one of $services (the services
     * publishing its port) when they are known, else any container. False only when that sample proves it gone: a
     * container it did not name is not "another service", and an account with no container sampled since its last
     * deploy finished may only be one whose containers the host cannot see.
     *
     * @param  ?list<string>  $services
     */
    public function appRunning(User $user, ?array $services): ?bool
    {
        $username = (string) $user->username;
        $seen = $this->containers[$username] ?? null;
        if ($seen === null) {
            return null;
        }

        if ($seen === []) {
            $lastSeen = $this->containersSeen[$username] ?? null;
            $finishedAt = $this->deployOf($user)['finished_at'] ?? null;
            if ($lastSeen === null || ($finishedAt !== null && $lastSeen->getTimestamp() < $finishedAt)) {
                return null;
            }

            return false;
        }

        if ($services === null || $services === []) {
            return true;
        }
        if (array_intersect($services, array_filter($seen, 'is_string')) !== []) {
            return true;
        }

        return in_array(null, $seen, true) ? null : false;
    }

    /** @return Collection<int, Tunnel> */
    public function tunnelsOf(User $user): Collection
    {
        return $this->tunnels[$user->id] ?? new Collection;
    }

    public function mainDomainOf(User $user): ?Domain
    {
        return $this->mainDomains[$user->id] ?? null;
    }

    /** @return ?array{cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int, sampled_at: string} */
    public function usageOf(User $user): ?array
    {
        return $this->usage[(string) $user->username] ?? null;
    }

    /** @return ?array{status: string, finished_at: ?int} */
    private function deployOf(User $user): ?array
    {
        return $this->deploys[(string) $user->username] ?? null;
    }

    /**
     * @param  list<string>  $usernames
     * @return array<string, true>
     */
    private static function queuedDeploys(array $usernames): array
    {
        $queued = Task::query()
            ->whereIn('username', $usernames)
            ->where('job_type', DeployProject::class)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->distinct()
            ->pluck('username')
            ->all();

        return array_fill_keys(array_map('strval', $queued), true);
    }

    /**
     * The tasks that start a project's containers again: a deploy, a rebuild, a push or restore into it, a copy of
     * another project (a clone, a staging copy or a fill), a fill or new project from a stored backup, an env var or
     * image change. Each is recorded under the project it starts. Until the host samples the new containers, the last
     * sample cannot prove the project down.
     */
    private const CONTAINER_STARTING_JOBS = [
        DeployProject::class,
        RebuildProject::class,
        PushState::class,
        RestoreBackup::class,
        RestoreBackupInto::class,
        RestoreStoredInto::class,
        CopyProject::class,
        CreateStaging::class,
        FillProject::class,
        FillFromStored::class,
        ApplyEnvVars::class,
        ApplyOperatorImage::class,
    ];

    /**
     * When each project's last task that started its containers again completed (unix time).
     *
     * @param  list<string>  $usernames
     * @return array<string, int>
     */
    private static function deployTasksFinished(array $usernames): array
    {
        $rows = Task::query()
            ->whereIn('username', $usernames)
            ->whereIn('job_type', self::CONTAINER_STARTING_JOBS)
            ->whereNotNull('completed_at')
            ->groupBy('username')
            ->selectRaw('username, MAX(completed_at) AS finished')
            ->toBase()
            ->get();

        $finished = [];
        foreach ($rows as $row) {
            if (is_string($row->finished) && $row->finished !== '') {
                $finished[(string) $row->username] = Carbon::parse($row->finished, 'UTC')->getTimestamp();
            }
        }

        return $finished;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, Collection<int, Tunnel>>
     */
    private static function tunnels(array $userIds): array
    {
        return Tunnel::query()
            ->whereIn('user_id', $userIds)
            ->with('domain')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id')
            ->map(static fn (Collection $tunnels): Collection => $tunnels->values())
            ->all();
    }

    /**
     * Each project's row for its own main domain.
     *
     * @param  Collection<int, User>  $users  by id
     * @return array<int, Domain>
     */
    private static function mainDomains(Collection $users): array
    {
        $names = $users->pluck('domain')->filter(static fn (mixed $d): bool => is_string($d) && $d !== '')->unique()->values()->all();
        if ($names === []) {
            return [];
        }

        $main = [];
        $rows = Domain::query()->whereIn('user_id', $users->keys()->all())->whereIn('domain', $names)->orderBy('id')->get();
        foreach ($rows as $domain) {
            if (! isset($main[$domain->user_id]) && $domain->domain === $users->get($domain->user_id)?->domain) {
                $main[$domain->user_id] = $domain;
            }
        }

        return $main;
    }
}
