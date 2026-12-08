<?php

namespace App\Lib\Backup;

use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System\Project;
use App\System\Services\Mysql;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The backups a project delete keeps (`keep_backups`): the completed ones that stored something. They are chosen,
 * and the project written down ({@see DeletedProjectSnapshot}), before anything is torn down; the teardown deletes
 * every other backup as it always has. Their files stay where they are, under the project's old name in each store.
 */
final class KeptBackups
{
    /** @param  list<int>  $ids */
    private function __construct(
        private readonly int $projectId,
        private readonly array $ids,
        private readonly string $kind,
        private readonly string $mysqlPrefix,
        private readonly ?DeletedProjectSnapshot $snapshot,
    ) {}

    /**
     * The project is written down only when a kept backup does not hold it yet, as after a teardown that failed
     * half-way: that asks the MySQL server about its users, and a server that cannot answer stops the delete here.
     */
    public static function of(Project $project, ?Mysql $mysql = null): self
    {
        $user = $project->model();
        $kept = BackupRecord::query()
            ->where('user_id', $user->id)
            ->with('items')
            ->orderBy('id')
            ->get()
            ->filter(self::keeps(...))
            ->values();
        $unrecorded = $kept->contains(static fn (BackupRecord $backup): bool => $backup->deleted_project === null);

        return new self(
            $user->id,
            $kept->map(static fn (BackupRecord $backup): int => $backup->id)->values()->all(),
            DeletedProjectSnapshot::kindOf($project),
            $user->getMysqlPrefix(),
            $unrecorded ? DeletedProjectSnapshot::of($project, $mysql ?? $project->system()->mysql()) : null,
        );
    }

    /** Whether a project delete with `keep_backups` keeps this backup: a completed one that stored something. */
    public static function keeps(BackupRecord $backup): bool
    {
        return $backup->backupStatus() === 'completed' && $backup->items->isNotEmpty();
    }

    /** @return list<int> */
    public function ids(): array
    {
        return $this->ids;
    }

    public function holds(int $backupId): bool
    {
        return in_array($backupId, $this->ids, true);
    }

    /**
     * What the project was goes onto the kept backups before the teardown starts. A delete run again after a teardown
     * that failed half-way finds it there and keeps it: the project it would read now has lost its domains or more.
     */
    public function recordProject(): void
    {
        if ($this->snapshot === null) {
            return;
        }

        foreach ($this->attached()->whereNull('deleted_project')->get() as $backup) {
            $backup->forceFill([
                'project_kind' => $this->kind,
                'mysql_prefix' => $this->mysqlPrefix,
                'deleted_project' => $this->snapshot->document,
                'mysql_password_hashes' => $this->snapshot->passwordHashes,
            ])->save();
        }
    }

    /**
     * The kept backups lose their project and the project row goes, in one transaction: when it fails, the backups are
     * still the project's and the delete can be run again.
     */
    public function detachDeleting(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->attached()->update(['user_id' => null, 'project_deleted_at' => now()]);
            $user->delete();
        });
    }

    /** @return Builder<BackupRecord> */
    private function attached(): Builder
    {
        return BackupRecord::query()->whereKey($this->ids)->where('user_id', $this->projectId);
    }
}
