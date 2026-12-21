<?php

namespace App\System\Project\Dind;

/** The project a copy's files came from, as far as those files name it. */
interface CopiedFrom
{
    public function username(): string;

    public function uid(): ?int;

    public function gid(): ?int;

    public function homeDir(): string;

    /**
     * The credentials {@see AppDatabase::provision()} handed its application, null when none is stored.
     *
     * @return array{connection: string, host: string, port: string, database: string, username: string, password: string}|null
     */
    public function appDatabase(): ?array;

    public function publicUrl(): ?string;

    /** @return array<string, mixed> its details, with their secrets decrypted */
    public function details(): array;

    /** @return ?array<string, mixed> the login a recipe generated for it */
    public function appCredentials(): ?array;
}
