<?php

namespace App\System\Project\Dind;

use App\Models\User;

/** A project that still exists, read from its row each time it is asked. */
final readonly class CopiedFromProject implements CopiedFrom
{
    public function __construct(private User $project) {}

    public function username(): string
    {
        return (string) $this->project->username;
    }

    public function uid(): ?int
    {
        return $this->project->getUid();
    }

    public function gid(): ?int
    {
        return $this->project->getGid();
    }

    public function homeDir(): string
    {
        return $this->project->getHomeDir();
    }

    public function appDatabase(): ?array
    {
        return AppDatabase::credentialsOf($this->project);
    }

    public function publicUrl(): ?string
    {
        return Networking::publicUrlOf($this->project);
    }

    public function details(): array
    {
        return $this->project->getDetails();
    }

    public function appCredentials(): ?array
    {
        return $this->project->getAppCredentials();
    }
}
