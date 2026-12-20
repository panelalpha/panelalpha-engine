<?php

namespace App\System\Project\Backup;

use App\Lib\Limits\ResourceLimit;
use App\Models\BackupItem;
use App\System\Project as UserProject;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Refuses a restore whose files and account config unpack to more entries than a project's inode limit, before any is
 * written: root unpacks past the account's inode quota, and the restore then reported success while the account could
 * not create a single file. A limit of 0 is a real zero; only UNLIMITED skips the check.
 */
final readonly class InodeLimit
{
    /** Not volumes: they land in the inner Docker store under its uids, which the account's quota never counts. */
    private const array COUNTED = ['files', 'config'];

    public function __construct(
        private UserProject $project,
    ) {}

    /**
     * @param  Collection<int, BackupItem>  $items
     * @param  array<int, string>  $stagedPaths  item id => where it was downloaded
     * @param  string  $whose  names the project in the refusal
     * @param  string  $remedy  what the caller can do instead
     *
     * @throws RuntimeException
     */
    public function assertFits(Collection $items, array $stagedPaths, string $whose, string $remedy): void
    {
        $limit = $this->project->model()->getInodesLimit();
        if ($limit === null || ResourceLimit::isUnlimited($limit)) {
            return;
        }

        $entries = 0;
        foreach ($items as $item) {
            $path = $stagedPaths[$item->id] ?? null;
            if ($path === null || ! in_array($item->details['type'] ?? null, self::COUNTED, true)) {
                continue;
            }
            $entries += TarEntries::count($path, $limit - $entries);
            if ($entries > $limit) {
                throw new RuntimeException(
                    "This backup's files unpack to more than {$whose} inode limit of {$limit} files and folders, so "
                    .'nothing was restored. '.$remedy,
                );
            }
        }
    }
}
