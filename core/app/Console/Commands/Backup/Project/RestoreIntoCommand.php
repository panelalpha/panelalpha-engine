<?php

namespace App\Console\Commands\Backup\Project;

use App\Console\Commands\Backup\RestoresIntoNewProject;
use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\LiveProjectSource;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use Illuminate\Console\Command;

class RestoreIntoCommand extends Command
{
    use ConfirmsChanges;
    use RestoresIntoNewProject;

    protected $signature = 'project:backup:restore-into
        {project : The project whose backup this is}
        {backup : Backup ID}
        {--as= : The new project\'s account name}
        {--domain= : The new project\'s main domain}
        {--force : Skip confirmation}';

    protected $description = 'Restore a project backup into a new project, in-process';

    /** The new project's limits, with the options `project:limit:set` takes. */
    public function __construct()
    {
        $this->signature .= self::limitOptions();

        parent::__construct();
    }

    public function handle(): int
    {
        $newUsername = trim((string) $this->option('as'));
        if ($newUsername === '') {
            $this->error('Pass the new project name with --as.');

            return 1;
        }

        $user = $this->sourceProject();
        $record = $user === null ? null : $this->sourceBackup($user);
        if ($user === null || $record === null) {
            return 1;
        }

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }

        if (! $this->option('force') && ! $this->confirm("Restore backup {$record->id} into a new project '{$newUsername}'?")) {
            $this->info('Cancelled.');

            return 0;
        }

        return $this->restoreInto($user, $record, $newUsername);
    }

    private function sourceProject(): ?User
    {
        $username = (string) $this->argument('project');
        $user = User::query()->where('username', $username)->first();
        if ($user === null) {
            $this->error("Project '{$username}' not found.");
        }

        return $user;
    }

    private function sourceBackup(User $user): ?BackupRecord
    {
        $backupId = (int) $this->argument('backup');
        $record = BackupRecord::query()->find($backupId);
        if ($record === null || $record->user_id !== $user->id) {
            $this->error("Backup '{$backupId}' not found for project '{$user->username}'.");

            return null;
        }

        return $record;
    }

    private function restoreInto(User $user, BackupRecord $record, string $newUsername): int
    {
        return $this->reportRestore(
            $record,
            fn (): User => $this->restoreFromLive($user, $record, $newUsername),
        );
    }

    /** The backup's manifest is read once, for the new project's kind and for the restore. */
    private function restoreFromLive(User $user, BackupRecord $record, string $newUsername): User
    {
        $source = LiveProjectSource::of($user, $record);

        return app(ProjectRestore::class)->restoreNowFrom($source, $record, $this->newProjectInput($source, $newUsername));
    }
}
