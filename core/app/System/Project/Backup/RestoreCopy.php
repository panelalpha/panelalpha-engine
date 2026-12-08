<?php

namespace App\System\Project\Backup;

use App\Models\BackupItem;
use App\System\Project as UserProject;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Mysql\ImportAccount;
use Closure;
use Illuminate\Support\Collection;
use Throwable;

/**
 * A backup restored into a new project rather than the one that owns it: the databases take the new
 * project's prefix, and the progress belongs to the new project while the backup records nothing.
 */
final readonly class RestoreCopy
{
    /**
     * @param  (Closure(BackupItem, string): void)|null  $checkStaged  refuses an item downloaded to the path given, before it is used
     * @param  bool  $keepsAside  the files the restore replaced stay aside for its caller to put back or discard
     * @param  (Closure(Throwable): void)|null  $failed  told what failed the restore, which records only its sentence
     */
    public function __construct(
        private string $sourcePrefix,
        private UserProject $target,
        private ?Closure $checkStaged = null,
        private bool $keepsAside = false,
        private ?Closure $failed = null,
    ) {}

    public function failed(Throwable $e): void
    {
        if ($this->failed !== null) {
            ($this->failed)($e);
        }
    }

    public function keepsAside(): bool
    {
        return $this->keepsAside;
    }

    /**
     * @param  Collection<int, BackupItem>  $items
     * @param  array<int, string>  $stagedPaths  item id => where it was downloaded
     */
    public function checkStaged(Collection $items, array $stagedPaths): void
    {
        if ($this->checkStaged === null) {
            return;
        }
        foreach ($items as $item) {
            ($this->checkStaged)($item, $stagedPaths[$item->id]);
        }
    }

    /**
     * A copy is complete only once its caller has started it, so this records the run and a failure
     * with its reason, never completion.
     */
    public function saveStatus(string $status, ?string $error = null): void
    {
        $target = $this->target->model();
        if ($error !== null) {
            $target->markRestoreFailed($error);

            return;
        }

        if ($status === 'completed') {
            return;
        }

        $target->mergeAsyncStatus(['restore' => $status]);
        $target->save();
    }

    public function databaseName(string $name): string
    {
        return DatabaseCopier::mapName($name, $this->sourcePrefix, $this->target->model()->getMysqlPrefix());
    }

    /** The new project's own account on $database, which a copied dump is loaded as. */
    public function account(string $database): ImportAccount
    {
        return $this->target->system()->mysql()->importAccount($this->target->model(), $database);
    }
}
