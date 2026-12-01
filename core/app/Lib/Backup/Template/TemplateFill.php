<?php

namespace App\Lib\Backup\Template;

use App\Lib\Project\ClassicAppType;
use App\Lib\Project\ProjectDeployState;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\TemplateSource;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\Support\JobDeadline;
use App\System;
use App\System\Privileged;
use App\System\Project as UserProject;
use App\System\Project\Backup\BackupRestore;
use App\System\Project\Backup\ProjectContent;
use App\System\Project\Backup\RestoredDatabases;
use App\System\Projects;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * An empty project filled from a template, as a new project is restored from one, keeping its name, domains, limits
 * and settings. What the restore replaces stays aside until the fill is done, so a failure puts the project back to
 * empty: its files and account config, its fields, document root and page, and none of the databases, users or routes
 * made for it.
 */
class TemplateFill
{
    private const string FAILED = '.template-fill-failed';

    public function __construct(
        private readonly System $system,
        private readonly ProjectRestore $restore,
        private readonly ClassicAppType $appType,
    ) {}

    public function fill(TemplateSource $source, BackupRecord $record, User $target): void
    {
        $before = FilledProject::before($target);
        $project = $this->system->project($target);

        try {
            $this->restoreInto($source, $record, $target, $project);
        } catch (Throwable $e) {
            throw $this->rollBack($project, $record, $before, $e);
        }
        $this->discardAside($project, $record);
        ProjectDeployState::forget($target->username);
        $target->markDeploySucceeded();
        $target->mergeAsyncStatus(['restore' => 'completed']);
        $target->save();
    }

    private function restoreInto(TemplateSource $source, BackupRecord $record, User $target, UserProject $project): void
    {
        $restored = new RestoredDatabases($this->system->mysql());
        $restored->refuseTakenNames($source, $record, $target);
        $target->applyDeploySnapshot($source->deploySnapshot());
        $target->save();
        $databases = $restored->create($source, $target, $record);
        $source->restoreBackupInto($record, $project);
        ProjectRestore::assertRestored($target);
        Projects::isDind($target)
            ? $this->restore->start($source, $target, $databases)
            : $source->serveRestoredSite($target, $databases);
        $this->serve($project);
        $source->settle($project);
    }

    /** The project already serves its domain: the restored app's port and rules are detected and its vhost rebuilt. */
    private function serve(UserProject $project): void
    {
        $domain = $project->model()->getMainDomain()
            ?? throw new RuntimeException("Project '{$project->username()}' has no main domain.");
        $project->syncGeneratedProxyRules();
        $domain->projectDomain()->rebuild();
        $this->system->reloadWebserver();
    }

    /** No route is detected here: an empty project has no application, and a route to one would answer 502. */
    private function serveAsBefore(User $target): void
    {
        foreach ($target->getDomains() as $domain) {
            $domain->projectDomain()->rebuild();
        }
        $this->system->reloadWebserver();
    }

    private function rollBack(UserProject $project, BackupRecord $record, FilledProject $before, Throwable $e): RuntimeException
    {
        $target = $project->model();
        $failures = [
            ...FilledProject::attempt('removing the started application and its volumes', fn () => $this->removeApplication($project)),
            ...FilledProject::attempt('putting the project\'s files back', fn () => $this->putFilesBack($project, $record)),
            ...$before->dropCreated($this->system->mysql()),
            ...FilledProject::attempt('putting the project\'s fields back', fn () => $before->restoreFields($this->appType)),
            ...FilledProject::attempt('removing the routes to the application', $before->dropCreatedRoutes(...)),
            ...FilledProject::attempt('serving the project\'s domains as before', fn () => $this->serveAsBefore($target)),
        ];
        $message = $failures === []
            ? $e->getMessage()
            : $e->getMessage().'; the project could not be put back to empty: '.implode(', ', $failures);
        if ($failures !== []) {
            Log::error("Template fill of '{$target->username}' left part of the fill behind", ['failures' => $failures]);
        }
        $target->markRestoreFailed($message);

        return new RuntimeException($message, 0, $e);
    }

    private function removeApplication(UserProject $project): void
    {
        if ($project->runsInDind() && $project->hasUserApp()) {
            $project->abortRunningDeploy(stopInnerDocker: false, removeVolumes: true);
        }
    }

    private function putFilesBack(UserProject $project, BackupRecord $record): void
    {
        if (! $project->runsInDind()) {
            $this->putHomeBack($project, BackupRestore::homeAside($record->id));

            return;
        }
        $content = ProjectContent::of($project, JobDeadline::startingNow());
        if ($this->exists($project, BackupRestore::PROJECT_PRE_RESTORE)) {
            $content->files->rollback(BackupRestore::PROJECT_PRE_RESTORE);
        }
        $content->config->rollBack();
        $project->fixPermissions();
    }

    /** Every entry the restore moved in goes, and every one it moved aside comes back. */
    private function putHomeBack(UserProject $project, string $aside): void
    {
        if (! $this->exists($project, $aside)) {
            return;
        }
        $home = rtrim($project->homeDirPath(), '/');
        $failed = $home.'/'.self::FAILED;
        $this->run(Privileged::files()->removeTree($failed));
        $this->run(Privileged::files()->makeDirectories($failed));
        foreach ($this->entries($home) as $entry) {
            if (! in_array($entry, [$aside, self::FAILED], true)) {
                $this->run(Privileged::files()->move($home.'/'.$entry, $failed.'/'));
            }
        }
        foreach ($this->entries($home.'/'.$aside) as $entry) {
            $this->run(Privileged::files()->move($home.'/'.$aside.'/'.$entry, $home.'/'));
        }
        $this->run(Privileged::files()->removeTree($failed, $home.'/'.$aside));
        $project->fixPermissions();
    }

    private function discardAside(UserProject $project, BackupRecord $record): void
    {
        try {
            $content = ProjectContent::of($project, JobDeadline::startingNow());
            if ($project->runsInDind()) {
                $content->files->discardAside(BackupRestore::PROJECT_PRE_RESTORE);
                $content->config->discardAside();
            } else {
                $content->home->discardAside(BackupRestore::homeAside($record->id));
            }
        } catch (Throwable $e) {
            Log::warning("The files a template fill of '{$project->username()}' replaced were not removed: ".$e->getMessage());
        }
    }

    private function exists(UserProject $project, string $entry): bool
    {
        $path = rtrim($project->homeDirPath(), '/').'/'.$entry;

        return $this->system->runProcess(Privileged::files()->exists($path))->getExitCode() === 0;
    }

    /** @return list<string> */
    private function entries(string $dir): array
    {
        $listed = $this->run(Privileged::files()->listAllNames($dir));

        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $listed) ?: []), static fn (string $entry): bool => $entry !== ''));
    }

    /** @param  list<string>  $argv */
    private function run(array $argv): string
    {
        return $this->system->exec($argv);
    }
}
