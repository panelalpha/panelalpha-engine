<?php

namespace App\Lib\Project\Restore;

use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Stored\StoredProject;
use App\Lib\Backup\Template\WordPressAdmin;
use App\Lib\Project\ClassicAppType;
use App\Lib\Task\CodedFailure;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Models\User;
use App\Support\JobBudget;
use App\System;
use App\System\Project;
use App\System\Project\Backup;
use App\System\Project\Backup\AccountConfigRestore;
use App\System\Project\Backup\HostArchive;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\Dind\WordPressEnvFile;
use App\System\Project\PhpHosting\WordPress\TemplateSite;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Services\Mysql\DatabaseCopyResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A backup in a store, a template or a project's backup, read from its manifest alone: no project, no row and no MySQL
 * user of this engine is asked about it. Each item is downloaded through this engine's store and checked against the
 * manifest's checksum, and an archive root unpacks is checked for what it may hold. A container brings its
 * ~/.panelalpha back too. A template's WordPress gets salts of its own and the administrator the request named; a
 * project's backup is that site coming back, so its WordPress keeps its users, keys and salts.
 */
final class TemplateSource implements RestoreSource
{
    private ?string $adminLogin = null;

    private ?string $adminError = null;

    /**
     * @param  bool  $keepsAside  the files and account config a fill replaces stay aside, for it to put back or discard
     *
     * @throws CodedFailure `backup_key_mismatch` for a backup whose secret values this engine cannot read
     */
    public function __construct(
        private readonly System $system,
        private readonly StoredBackups $library,
        private readonly StoredBackup $template,
        private readonly ?WordPressAdmin $admin = null,
        private readonly bool $keepsAside = false,
    ) {
        $unreadable = $template->keyFailure();
        if ($unreadable !== null) {
            throw $unreadable;
        }
    }

    public static function of(StoredBackup $template, ?WordPressAdmin $admin = null, bool $keepsAside = false): self
    {
        return new self(app(System::class), app(StoredBackups::class), $template, $admin, $keepsAside);
    }

    public function template(): ?string
    {
        return $this->runsInContainers() ? 'dind' : null;
    }

    public function username(): string
    {
        return $this->template->manifest->username();
    }

    public function runsInContainers(): bool
    {
        return $this->template->manifest->runsInContainers();
    }

    public function mysqlPrefix(): string
    {
        return $this->template->manifest->mysqlPrefix();
    }

    public function databases(): array
    {
        return $this->template->manifest->databases();
    }

    public function mysqlUsers(): array
    {
        return $this->template->manifest->mysqlUsers();
    }

    public function grantsOf(string $user): array
    {
        return $this->template->manifest->grantsOf($user);
    }

    public function nativePasswordHash(string $user): ?string
    {
        return $this->template->manifest->nativePasswordHashOf($user);
    }

    public function ownsAppDatabase(): bool
    {
        return $this->template->manifest->appDatabase() !== null;
    }

    public function deploySnapshot(): array
    {
        return $this->template->manifest->deploySnapshot();
    }

    /** A template is where new projects start, each with its own gate: the template's is not handed on. */
    public function siteProtection(): array
    {
        return [];
    }

    /** A project's backup brings its salt back; a template is where new projects start, each with a salt of its own. */
    public function secretsDetails(string $username): array
    {
        $manifest = $this->template->manifest;
        if ($manifest->isTemplate()) {
            return [];
        }

        return AccountSecrets::restoredDetails($username, $manifest->username(), AccountSecrets::saltIn($manifest->environment()));
    }

    /**
     * The restore records its own failure on $target and what failed it is thrown on, so its task can carry the failure's
     * code; the account config follows only a restore that went through.
     */
    public function restoreBackupInto(BackupRecord $record, Project $target, ?callable $log = null): void
    {
        $failure = null;
        $backup = Backup::templateFor($target, $record, $this->mysqlPrefix(), $this->checkStaged(...), $this->keepsAside, static function (Throwable $e) use (&$failure): void {
            $failure = $e;
        });
        if ($log !== null) {
            $backup->reportingSteps(\Closure::fromCallable($log));
        }
        $backup->restore();
        if ($failure !== null) {
            throw $failure;
        }
        if (($target->model()->asyncStatus()['restore'] ?? null) === 'failed' || ! $this->runsInContainers()) {
            return;
        }
        $this->restoreConfig($record, $target);
    }

    public function repointCopiedFiles(Project $target): void
    {
        $project = new StoredProject($this->template->manifest);
        $target->repointRunFileCopiedFrom($project);
        $target->adoptEnvVarsCopiedFrom($project);
        $target->adoptAppCredentialsCopiedFrom($project);
        $target->repointAppFilesCopiedFrom($project);
    }

    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void
    {
        $this->system->projects()->serveSiteCopiedFrom((new StoredProject($this->template->manifest))->site(), $target, $databases);
    }

    /**
     * A WordPress answers on $target's domain, a template's with salts of its own; then the administrator is set, and a
     * failure there is recorded rather than thrown, since the site itself is in place.
     */
    public function settle(Project $target): void
    {
        if (! $this->template->manifest->isWordPress()) {
            return;
        }
        $user = $target->model();
        if ($target->runsInDind()) {
            RestoredContainerSite::in($this->system)->pointAtItself($user, $this->templateHosts());
        } elseif (! $this->keepsIdentity()) {
            $this->siteOf($user)->renewSalts();
        }
        $this->claimAdmin($user);
    }

    /** The login the WordPress administrator rule picked; null without WordPress or when it could not be set. */
    public function adminLogin(): ?string
    {
        return $this->adminLogin;
    }

    public function adminError(): ?string
    {
        return $this->adminError;
    }

    /** @throws CodedFailure `archive_unsafe` for an archive root would unpack that holds what no account may get */
    private function checkStaged(BackupItem $item, string $path): void
    {
        if (! in_array($item->details['type'] ?? null, HostArchive::TYPES, true)) {
            return;
        }
        try {
            HostArchive::assertSafe(basename($item->remote_path), $path, JobBudget::SECONDS);
        } catch (\InvalidArgumentException $e) {
            throw new CodedFailure('archive_unsafe', $e->getMessage(), $e);
        }
    }

    /** ~/.panelalpha, which the restore of a backup leaves out, with a template's container WordPress keys and salts made new. */
    private function restoreConfig(BackupRecord $record, Project $target): void
    {
        $config = new AccountConfigRestore($target, $record, $this->checkStaged(...), $this->keepsAside);
        if ($config->restore($this->library->storage($this->template->location->container)) && ! $this->keepsIdentity()) {
            (new WordPressEnvFile($target))->renewSalts();
        }
    }

    private function keepsIdentity(): bool
    {
        return $this->template->location->keepsIdentity();
    }

    /** @return list<string> the hosts the template's WordPress answered on, with its project's domains */
    private function templateHosts(): array
    {
        $manifest = $this->template->manifest;
        $wordPress = $manifest->wordPress();
        $hosts = [
            $manifest->domain(),
            $manifest->mainDomain(),
            parse_url((string) ($wordPress['home'] ?? ''), PHP_URL_HOST),
            parse_url((string) ($wordPress['siteurl'] ?? ''), PHP_URL_HOST),
        ];

        return array_values(array_unique(array_filter($hosts, static fn (mixed $host): bool => is_string($host) && $host !== '')));
    }

    private function claimAdmin(User $user): void
    {
        if ($this->admin === null) {
            return;
        }
        try {
            $this->adminLogin = $this->siteOf($user)->claimAdmin($this->admin);
        } catch (Throwable $e) {
            $this->adminError = $e->getMessage();
            Log::warning("The WordPress administrator of '{$user->username}' could not be set: ".$e->getMessage());
        }
    }

    private function siteOf(User $user): TemplateSite
    {
        $path = $this->runsInContainers() ? null : ClassicAppType::installPathOf($user);

        return new TemplateSite(WordPress::for($user, $path, $this->system, skipPlugins: true));
    }
}
