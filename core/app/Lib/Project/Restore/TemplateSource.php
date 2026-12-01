<?php

namespace App\Lib\Project\Restore;

use App\Lib\Backup\Template\Template;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Lib\Backup\Template\TemplateProject;
use App\Lib\Backup\Template\WordPressAdmin;
use App\Lib\Project\ClassicAppType;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Models\User;
use App\Support\JobBudget;
use App\Support\JobDeadline;
use App\System;
use App\System\Project;
use App\System\Project\Backup;
use App\System\Project\Backup\BackupTransfer;
use App\System\Project\Backup\HostArchive;
use App\System\Project\Backup\ProjectContent;
use App\System\Project\Backup\StagingDirectory;
use App\System\Project\Dind\WordPressEnvFile;
use App\System\Project\PhpHosting\WordPress\ContainerSiteCopy;
use App\System\Project\PhpHosting\WordPress\TemplateSite;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Services\Mysql\DatabaseCopyResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A template in a backup store, read from its manifest alone: no project, no row and no MySQL user of this engine is
 * asked about it. Each item is downloaded through this engine's store and checked against the manifest's checksum, and
 * an archive root unpacks is checked for what it may hold. A container template brings its ~/.panelalpha back too; a
 * WordPress gets salts of its own and the administrator the request named.
 */
final class TemplateSource implements RestoreSource
{
    private const string NATIVE_PASSWORD = 'mysql_native_password';

    private const string CONFIG_STAGING = 'template-config';

    private const int CONTAINER_ATTEMPTS = 24;

    private const int CONTAINER_RETRY_SECONDS = 5;

    private ?string $adminLogin = null;

    private ?string $adminError = null;

    /** @param  bool  $keepsAside  the files and account config a fill replaces stay aside, for it to put back or discard */
    public function __construct(
        private readonly System $system,
        private readonly TemplateLibrary $library,
        private readonly Template $template,
        private readonly ?WordPressAdmin $admin = null,
        private readonly bool $keepsAside = false,
    ) {}

    public static function of(Template $template, ?WordPressAdmin $admin = null, bool $keepsAside = false): self
    {
        return new self(app(System::class), app(TemplateLibrary::class), $template, $admin, $keepsAside);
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
        $manifest = $this->template->manifest;

        return $manifest->pluginOf($user) === self::NATIVE_PASSWORD ? $manifest->passwordHashOf($user) : null;
    }

    public function ownsAppDatabase(): bool
    {
        return $this->template->manifest->appDatabase() !== null;
    }

    public function deploySnapshot(): array
    {
        return $this->template->manifest->deploySnapshot();
    }

    /** The restore records its own failure on $target; the account config follows only a restore that went through. */
    public function restoreBackupInto(BackupRecord $record, Project $target): void
    {
        Backup::templateFor($target, $record, $this->mysqlPrefix(), $this->checkStaged(...), $this->keepsAside)->restore();
        if (($target->model()->asyncStatus()['restore'] ?? null) === 'failed' || ! $this->runsInContainers()) {
            return;
        }
        $this->restoreConfig($record, $target);
    }

    public function repointCopiedFiles(Project $target): void
    {
        $project = new TemplateProject($this->template->manifest);
        $target->repointRunFileCopiedFrom($project);
        $target->adoptEnvVarsCopiedFrom($project);
        $target->adoptAppCredentialsCopiedFrom($project);
        $target->repointAppFilesCopiedFrom($project);
    }

    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void
    {
        $this->system->projects()->serveSiteCopiedFrom((new TemplateProject($this->template->manifest))->site(), $target, $databases);
    }

    /**
     * A WordPress answers on $target's domain with salts of its own; then the administrator is set, and a failure there
     * is recorded rather than thrown, since the site itself is in place.
     */
    public function settle(Project $target): void
    {
        if (! $this->template->manifest->isWordPress()) {
            return;
        }
        $user = $target->model();
        $target->runsInDind() ? $this->pointContainerSiteAtItself($user) : $this->siteOf($user)->renewSalts();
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

    /** @throws \InvalidArgumentException for an archive root would unpack that holds what no account may get */
    private function checkStaged(BackupItem $item, string $path): void
    {
        if (in_array($item->details['type'] ?? null, HostArchive::TYPES, true)) {
            HostArchive::assertSafe(basename($item->remote_path), $path, JobBudget::SECONDS);
        }
    }

    /** ~/.panelalpha, which the restore of a backup leaves out, with a container WordPress's keys and salts made new. */
    private function restoreConfig(BackupRecord $record, Project $target): void
    {
        $item = $record->items->first(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === 'config');
        if ($item === null) {
            return;
        }
        $deadline = JobDeadline::startingNow();
        $staging = new StagingDirectory($target);
        $stagingDir = $staging->path($target->username(), self::CONFIG_STAGING);
        $staging->ensure($stagingDir);
        try {
            $storage = $this->library->storage($this->template->location->container);
            $path = (new BackupTransfer($record, $deadline))->download(collect([$item]), $storage, $stagingDir)[$item->id];
            $this->checkStaged($item, $path);
            $content = ProjectContent::of($target, $deadline);
            $content->config->restore($path, $content->files, $this->keepsAside);
            (new WordPressEnvFile($target))->renewSalts();
        } finally {
            $staging->clean($stagingDir);
        }
    }

    /** The database may still be starting with the stack, so the rewrite is tried again for a while. */
    private function pointContainerSiteAtItself(User $user): void
    {
        $copy = new ContainerSiteCopy(fn (User $project): WordPress => WordPress::for($project, system: $this->system, skipPlugins: true));
        for ($attempt = 1; ; $attempt++) {
            try {
                if (! $copy->pointCopyAtItself($user, $this->templateHosts())) {
                    Log::warning("WordPress in '{$user->username}' uses a database another project owns; its addresses were not rewritten.");
                }

                return;
            } catch (\RuntimeException $e) {
                if ($attempt >= self::CONTAINER_ATTEMPTS) {
                    throw $e;
                }
                sleep(self::CONTAINER_RETRY_SECONDS);
            }
        }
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
