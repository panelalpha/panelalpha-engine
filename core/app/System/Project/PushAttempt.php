<?php

namespace App\System\Project;

use App\Models\User;
use App\System\Project;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\HeldImage;
use App\System\Project\Dind\ProvisionedAppDatabase;
use App\System\Project\PhpHosting\WordPress\KeptSite;
use App\System\Services\Mysql\DatabaseCopyResult;
use App\System\Services\Mysql\TableReplacement;

/**
 * One push, or fill of an empty project, from a source project into a target: what it copies, where it stages the
 * copy, and what it has changed on the target so far, which is what a rollback undoes.
 */
final class PushAttempt
{
    /** @var array<string, string> destination database => rollback dump */
    public array $rollbacks = [];

    /** @var list<string> */
    public array $createdDatabases = [];

    /** @var list<string> MySQL users a fill created for the target, which its rollback drops */
    public array $createdUsers = [];

    /** A fill's target main domain document root before the copy took the source's, which its rollback puts back. */
    public ?string $documentRootBefore = null;

    /** A fill's target app port and routes before its domain was routed to the copied app; null when it was not. */
    public ?RoutingBefore $routingBefore = null;

    /** @var array<string, string> destination PostgreSQL database => rollback dump */
    public array $pgsqlRollbacks = [];

    /** @var list<string> */
    public array $pgsqlCreated = [];

    public ?ProvisionedAppDatabase $provisioned = null;

    public ?TableReplacement $tableReplacement = null;

    /**
     * The source's table checksums read just before its MySQL databases were copied, which the push records for the
     * pair once it committed ({@see TableBaseline}); null when nothing is recorded.
     *
     * @var ?list<array{database: string, name: string, checksum: string}>
     */
    public ?array $sourceChecksums = null;

    public ?HeldImage $heldImage = null;

    /** Whether the push staged volume data in the target's home, which a rollback puts back or drops. */
    public bool $volumesStaged = false;

    /**
     * The home entries a push into a classic home replaces: the site's own directory, as staged and as the target had
     * it. Null when the whole home was staged (a container project, or a site served from the home itself).
     *
     * @var ?list<string>
     */
    public ?array $siteEntries = null;

    public bool $volumesSwapStarted = false;

    /** Whether the target started on what the push copied, so a rollback starts it again on its own data. */
    public bool $targetStarted = false;

    /** Whether this push keeps a {@see PushJournal}, which it removes once it has committed or rolled back. */
    public bool $journaled = false;

    /** Rollback dumps a failed push left behind, which this push refuses to overwrite. */
    public bool $keptRollbacks = false;

    /**
     * The database and table restores a rollback could not finish: only these leave the target's data in question, so
     * only these keep the rollback dumps. A target that could not be started again has its own data back already.
     *
     * @var list<string>
     */
    public array $unrestoredData = [];

    public DatabaseCopyResult $result;

    /** @var array<string, string> MySQL names the pushed files were pointed at the target's with, source => target */
    public array $loginRenames = [];

    public ?KeptSite $keptSite = null;

    /** The target's WordPress was put in maintenance for the push: in its live directory, in the staged copy. */
    public bool $heldLive = false;

    public bool $heldIncoming = false;

    /** @var list<string> */
    public array $containerHosts = [];

    public readonly string $incomingDir;

    public readonly string $prePushDir;

    public readonly string $volumeStagingDir;

    /**
     * @param  list<array{database: string, name: string}>|null  $tables
     * @param  array<string, mixed>  $targetSnapshot  the target's deploy fields before the push
     */
    public function __construct(
        public readonly User $from,
        public readonly User $to,
        public readonly bool $files,
        public readonly bool $databases,
        public readonly ?array $tables,
        public readonly array $targetSnapshot,
        public readonly Project $fromProject,
        public readonly Project $toProject,
        public readonly string $fromHome,
        public readonly string $toHome,
        /** The target's database dumps a rollback replays, outside its home. */
        public readonly string $rollbackDir,
        public readonly bool $isDindDest,
        public readonly HomeSwap $homeSwap,
    ) {
        $this->incomingDir = $toHome.'/.incoming';
        $this->prePushDir = $toHome.'/.pre-push';
        $this->volumeStagingDir = $toHome.'/'.CopyVolumes::STAGING;
        $this->result = new DatabaseCopyResult;
    }

    /** Whether the push copies databases one table at a time. */
    public function replacesTables(): bool
    {
        return $this->tables !== null;
    }
}
