<?php

namespace App\System\Project\Deployment;

use App\Lib\Deploy\Source\ArchiveImportMode;
use App\Lib\Domains\PublicUrl;
use App\Lib\Findings\Finding;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind\AppHealth;
use RuntimeException;

/**
 * Deploy mechanics for a project on a plain compose template (wordpress, static, ...) rather than DinD. The source
 * steps are no-ops on purpose: a template project has no repository, and provision() forces `dind` on one that does.
 */
final class TemplateDeployMechanics implements DeployMechanics
{
    public function __construct(private ProjectAggregate $project) {}

    public function user(): ModelsUser
    {
        return $this->project->model();
    }

    public function requireMainDomain(): DomainModel
    {
        $domain = $this->user()->getMainDomain();
        if ($domain === null) {
            throw new RuntimeException("Project '{$this->user()->username}' has no main domain.");
        }

        return $domain;
    }

    public function hasGitProject(): bool
    {
        return $this->user()->hasGitProject();
    }

    public function isDindWithoutGit(): bool
    {
        return $this->user()->getTemplate() === 'dind' && ! $this->user()->hasGitProject();
    }

    public function prepareHostingEnvironment(): void
    {
        $this->project->createDirectories();
        $osUser = $this->project->syncLinuxUser();
        $this->user()->setDetails([
            'UID' => $osUser['UID'],
            'GID' => $osUser['GID'],
        ]);
        $this->user()->save();
        // Before the first file the account writes: a reused uid may still carry an earlier holder's quota.
        $this->project->configureQuota();
        $this->project->createFromTemplate();
        $this->project->up();
        $this->project->fixPermissions();
        $this->project->waitForAllRunning();
    }

    public function removedTheAccount(): bool
    {
        return false;
    }

    public function ingestApplicationSource(): void
    {
        if ($this->user()->hasGitProject()) {
            $this->project->preCheckUserApp();
            $this->project->cloneUserApp();

            return;
        }

        $this->project->prepareUserAppFromSources();
    }

    public function isApplicationEnvironmentRunning(): bool
    {
        return $this->project->isRunning();
    }

    /** The template path has no generations to note. */
    public function recordRunningVersion(): void {}

    /** The template path runs no account container to repair. */
    public function repairAccountMapping(): void {}

    public function syncHostingForCheckoutRebuild(bool $reuseRunning): void
    {
        throw new RuntimeException('Checkout rebuild requires a DinD project.');
    }

    public function syncHostingForSourceRebuild(?string $zipPath, ArchiveImportMode $mode = ArchiveImportMode::Replace): void
    {
        throw new RuntimeException('Source rebuild requires a DinD project.');
    }

    public function ingestForWipeRebuild(?string $zipPath): void
    {
        throw new RuntimeException('Wipe rebuild requires a DinD project.');
    }

    public function reprepareApplicationFromCheckout(): void
    {
        throw new RuntimeException('Checkout rebuild requires a DinD project.');
    }

    public function ingestArchive(string $zipPath, ArchiveImportMode $mode = ArchiveImportMode::Replace): void
    {
        throw new RuntimeException('Archive deploy requires a DinD project.');
    }

    public function publishDomain(DomainModel $domain): void
    {
        $domain->projectDomain()->create();
    }

    public function startApplication(): array
    {
        return $this->project->startUserApp();
    }

    public function abortPartialDeploy(bool $removeVolumes = false): void
    {
        $this->project->abortRunningDeploy(removeVolumes: $removeVolumes);
    }

    public function settleRedeploy(bool $succeeded): void {}

    public function servingWarnings(): array
    {
        return AppHealth::servingWarnings($this->user()->getDetails());
    }

    /** Reads the account's own domain column, as this path always did, not $domain. */
    public function publicUrlWarnings(DomainModel $domain): array
    {
        return PublicUrl::warnings($this->user()->domain, $this->user()->getDetails());
    }

    public function customEnvFailureHint(): ?string
    {
        if (! $this->user()->usedCustomEnvVars()) {
            return null;
        }

        return 'Deploy failed with custom environment variables — consider retrying without them to see whether they caused it.';
    }

    public function persistPartialSuccess(array $warnings): void
    {
        $this->user()->setDetails([
            'deployment_warnings' => Finding::storable($warnings),
            'deployment_status' => 'partial',
            'error' => null,
        ]);
        $this->user()->save();
    }

    /**
     * markDeploySucceeded() also clears deployment_warnings, so a clean deploy does not inherit a partial one's;
     * DindDeployMechanics does the same.
     */
    public function persistSuccess(): void
    {
        $this->user()->markDeploySucceeded();
        $this->user()->save();
    }

    /** A template project builds no images of its own: nothing to trim. */
    public function afterServing(): void {}
}
