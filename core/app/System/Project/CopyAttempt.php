<?php

namespace App\System\Project;

use App\Models\User;
use App\System\Project;
use App\System\Services\Mysql\DatabaseCopyResult;

/**
 * One clone or staging copy of a source project into a new destination: what
 * it copies, and what it has copied so far.
 */
final class CopyAttempt
{
    public ?DatabaseCopyResult $databaseResult = null;

    /**
     * The source's table checksums read just before its MySQL databases were copied, which the copy records for the
     * pair once it finished ({@see TableBaseline}); null when nothing is recorded.
     *
     * @var ?list<array{database: string, name: string, checksum: string}>
     */
    public ?array $sourceChecksums = null;

    /** @var list<string> */
    public array $volumeWarnings = [];

    /** @var list<string> the source's cron jobs, which the copy has disabled */
    public array $disabledCronJobs = [];

    /** Set while the copy holds a source that ran stopped, so it is started again; never for one that was stopped. */
    public bool $sourcePaused = false;

    /** @var list<string> */
    public array $containerHosts = [];

    public function __construct(
        public readonly User $source,
        public readonly User $dest,
        public readonly Project $sourceProject,
        public readonly Project $destProject,
        public readonly bool $isDindDest,
        public readonly bool $asStaging,
        public readonly bool $copyDatabases,
    ) {}
}
