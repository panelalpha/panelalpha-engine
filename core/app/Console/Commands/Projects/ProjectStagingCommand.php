<?php

namespace App\Console\Commands\Projects;

use App\Http\Requests\ProjectStagingRequest;
use App\Lib\Domains\CopyDomain;
use App\Lib\Helper;
use App\Lib\Project\ProjectNameRefusal;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Projects;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ProjectStagingCommand extends Command
{
    protected $aliases = ['users:staging'];

    protected $signature = 'project:staging {project : Live project username} {--new-username=} {--domain=}';

    protected $description = 'Create a linked staging mirror of a live project, container or classic hosting alike (synchronous)';

    public function handle(): int
    {
        $username = (string) $this->argument('project');
        $source = User::findByUsername($username);
        if (! $source) {
            $this->error("No such project: '{$username}'");

            return 1;
        }

        $dest = null;

        try {
            $system = app(System::class);

            $newUsername = $this->stagingUsername($source, $system);
            if ($newUsername === null) {
                return 1;
            }

            $destDomain = $this->stagingDomain($source, $newUsername);
            if ($destDomain === null) {
                return 1;
            }

            if ($this->hostingExists($source, $newUsername)) {
                $this->error(ProjectNameRefusal::heldOnHost($newUsername, app(System::class)));
                $this->line(self::freeAName($newUsername));

                return 1;
            }

            ProjectStagingRequest::assertCanCreate($source, $newUsername.'_');
            $system->projects()->assertCopiedDatabaseNamesFree($source, $newUsername.'_', true);
            Projects::assertIdle($source);
            $dest = $source->makePendingStaging($newUsername, $destDomain, 'artisan');
            $system->projects()->copy($source->username, $dest->username);

            $this->info($dest->username.' '.$dest->domain);

            return 0;
        } catch (\Throwable $e) {
            $this->error(self::failureMessage($e));
            $this->deleteDestIfExists($dest);

            return 1;
        }
    }

    /** The engine's own messages name no command; a command's output may. */
    private static function freeAName(string $name): string
    {
        return "Free it with `pae project:orphan:delete {$name} --force`, once `pae project:orphan:list` shows what holds it.";
    }

    /** The staging username from --new-username or generated, or null once a refusal has been printed. */
    private function stagingUsername(User $source, System $system): ?string
    {
        $newUsername = self::lowercaseOption($this->option('new-username'))
            ?? Helper::generateCloneUsername($source->username);
        if ($newUsername === null) {
            $this->error('Could not generate an available username for the staging project.');

            return null;
        }

        $refusal = ProjectNameRefusal::messageFor($newUsername, $system);
        if ($refusal !== null) {
            $this->error($refusal);

            return null;
        }

        return $newUsername;
    }

    /** The staging domain from --domain (without "www.") or planned, or null once a refusal has been printed. */
    private function stagingDomain(User $source, string $newUsername): ?CopyDomain
    {
        $destDomain = CopyDomain::forStaging($source->domain, self::lowercaseOption($this->option('domain')));
        if ($destDomain === null) {
            $this->error('Could not generate an available staging domain.');

            return null;
        }

        $refusal = $destDomain->refusal($newUsername, $source);
        if ($refusal !== null) {
            $this->error($refusal['message']);

            return null;
        }

        return $destDomain;
    }

    private function hostingExists(User $source, string $newUsername): bool
    {
        $probe = User::make([
            'username' => $newUsername,
            'email' => $source->email,
        ]);

        return $this->project($probe)->hostingExists();
    }

    private static function lowercaseOption(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? strtolower($value) : null;
    }

    /** A validation failure is reported by its first message, anything else by its own. */
    private static function failureMessage(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return collect($e->errors())->flatten()->first() ?? $e->getMessage();
        }

        return $e->getMessage();
    }

    private function deleteDestIfExists(?User $dest): void
    {
        if ($dest === null) {
            return;
        }

        $existing = User::findByUsername($dest->username);
        if ($existing === null) {
            return;
        }

        try {
            $this->project($existing)->destroy();
        } catch (\Throwable $cleanup) {
            Log::error('project:staging cleanup failed', [
                'dest' => $dest->username,
                'exception' => $cleanup,
            ]);
        }
    }

    protected function project(User $user): Project
    {
        return $user->project();
    }
}
