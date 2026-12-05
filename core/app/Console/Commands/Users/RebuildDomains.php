<?php

namespace App\Console\Commands\Users;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Models\User;
use App\System;

class RebuildDomains extends ProjectFleetCommand
{
    /** Older spellings still answer, so nothing scripted against them breaks. */
    protected $aliases = ['projects:rebuild-domains', 'users:rebuild-domains'];

    protected $signature = 'project:domain:rebuild'.ProjectOptions::SIGNATURE
        .' {--no-reload : Write every domain\'s configuration without reloading the webserver}';

    protected $description = 'Recreate the webserver configuration for a project\'s domains';

    protected function progress(User $user): string
    {
        return "Rebuilding domains for project '{$user->username}'...";
    }

    protected function applyTo(User $user): void
    {
        foreach ($user->domains as $domain) {
            $this->info("  Rebuilding domain '{$domain->domain}'...");
            $domain->projectDomain()->rebuild();
        }
        if (! $this->option('no-reload')) {
            $user->project()->reloadWebserver();
        }
    }

    /**
     * The reload is skipped with --no-reload: a switch between the proxy servers writes both sides before either
     * container is started, and the container that reads a configuration is the one that is started next.
     */
    protected function afterAll(): void
    {
        if ($this->option('no-reload')) {
            return;
        }
        (new System)->webserver()->reload();
    }
}
