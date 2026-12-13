<?php

namespace App\Console\Commands\Projects;

use App\Exceptions\ProjectBusyException;
use App\Lib\Project\ProjectRebuild;
use App\Models\User;
use App\System;
use App\System\Projects;
use Illuminate\Console\Command;

class ProjectPushCommand extends Command
{
    protected $aliases = ['users:push'];

    protected $signature = 'project:push {project : Source username} {target : Destination username}';

    protected $description = 'Push project state from source to paired target (synchronous)';

    public function handle(): int
    {
        $fromUsername = (string) $this->argument('project');
        $toUsername = (string) $this->argument('target');

        $from = User::findByUsername($fromUsername);
        if (! $from) {
            $this->error("No such project: '{$fromUsername}'");

            return 1;
        }

        $to = User::findByUsername($toUsername);
        if (! $to) {
            $this->error("No such project: '{$toUsername}'");

            return 1;
        }

        try {
            Projects::assertCanPush($from, $to);
            // Checked and flagged under both projects' locks, so a push the API accepts at the same time is refused.
            app(ProjectRebuild::class)->whileBothIdle($from, $to, static function () use ($from, $to): void {
                Projects::assertPushIdle($from->refresh(), $to->refresh());

                $to->mergeAsyncStatus([
                    'push' => 'running',
                    'source' => 'artisan',
                ]);
                $to->setDetails(['error' => null]);
                $to->save();
            });

            (new System)->projects()->pushToApp($fromUsername, $toUsername);

            $this->info("Push completed: {$fromUsername} -> {$toUsername}");

            return 0;
        } catch (ProjectBusyException $e) {
            $this->error($e->getMessage());

            return 1;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
    }
}
