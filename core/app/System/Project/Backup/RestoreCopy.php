<?php

namespace App\System\Project\Backup;

use App\Lib\Limits\ResourceLimit;
use App\Models\BackupItem;
use App\System\Project as UserProject;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Mysql\ImportAccount;
use Closure;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * A backup restored into a new project rather than the one that owns it: the databases take the new
 * project's prefix, and the progress belongs to the new project while the backup records nothing.
 */
final readonly class RestoreCopy
{
    /** The item types unpacked into the account's own disk. */
    private const array UNPACKED_ON_DISK = ['files', 'volume', 'config'];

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
     * Refuses a restore whose files and volumes unpack to more than the new project's disk limit, before any is
     * written: root unpacks past the account's quota, leaving the account unable to write anything. Database dumps
     * go to the database server and are not counted. A limit of 0 is a real zero; only UNLIMITED skips the check.
     *
     * @param  Collection<int, BackupItem>  $items
     * @param  array<int, string>  $stagedPaths  item id => where it was downloaded
     *
     * @throws RuntimeException
     */
    public function assertFitsDiskLimit(Collection $items, array $stagedPaths): void
    {
        $limitMb = $this->target->model()->getDiskSpaceLimit();
        if ($limitMb === null || ResourceLimit::isUnlimited($limitMb)) {
            return;
        }

        $limitBytes = $limitMb * 1024 * 1024;
        $unpacked = 0;
        foreach ($items as $item) {
            $path = $stagedPaths[$item->id] ?? null;
            if ($path === null || ! in_array($item->details['type'] ?? null, self::UNPACKED_ON_DISK, true)) {
                continue;
            }
            $unpacked += UnpackedSize::of($path, $limitBytes - $unpacked);
            if ($unpacked > $limitBytes) {
                throw new RuntimeException(
                    "This backup's files unpack to more than the new project's disk limit of {$limitMb} MB, so nothing "
                    .'was restored. Restore it into a project with a larger disk limit, or -1 for none.',
                );
            }
        }
    }

    /**
     * {@see assertFitsDiskLimit()} for the new project's inode limit.
     *
     * @param  Collection<int, BackupItem>  $items
     * @param  array<int, string>  $stagedPaths  item id => where it was downloaded
     *
     * @throws RuntimeException
     */
    public function assertFitsInodeLimit(Collection $items, array $stagedPaths): void
    {
        (new InodeLimit($this->target))->assertFits(
            $items,
            $stagedPaths,
            "the new project's",
            'Restore it into a project with a larger inode limit, or -1 for none.',
        );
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
