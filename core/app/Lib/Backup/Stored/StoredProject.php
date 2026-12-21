<?php

namespace App\Lib\Backup\Stored;

use App\Models\User;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\CopiedFrom;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\PhpHosting\CopiedSite;

/** The project a backup in a store was taken of, as far as its restored files name it: read from the manifest alone. */
final readonly class StoredProject implements CopiedFrom
{
    public function __construct(private StoredManifest $manifest) {}

    public function username(): string
    {
        return $this->manifest->username();
    }

    public function uid(): ?int
    {
        return $this->manifest->uid();
    }

    public function gid(): ?int
    {
        return $this->manifest->gid();
    }

    public function homeDir(): string
    {
        return $this->manifest->homeDir();
    }

    public function appDatabase(): ?array
    {
        return AppDatabase::credentialsIn($this->details(), $this->manifest->mysqlPrefix());
    }

    public function publicUrl(): ?string
    {
        return $this->manifest->publicUrl();
    }

    /** The deploy snapshot and the environment, with the application database password and the secrets' salt under the keys a project keeps them. */
    public function details(): array
    {
        $environment = $this->manifest->environment();
        $password = $environment['app_database_password'] ?? null;

        return [
            ...$this->manifest->deploySnapshot(),
            ...User::copiedEnvDetails($environment),
            'app_credentials' => $this->appCredentials(),
            AppDatabase::PASSWORD_DETAIL => is_string($password) && $password !== '' ? $password : null,
            AccountSecrets::SALT_DETAIL => AccountSecrets::saltIn($environment),
        ];
    }

    public function appCredentials(): ?array
    {
        $stored = $this->manifest->environment()['app_credentials'] ?? null;

        return is_array($stored) && $stored !== [] ? $stored : null;
    }

    /** Where the PHP hosting site was served, and where its WordPress was installed. */
    public function site(): CopiedSite
    {
        $domain = $this->manifest->domain();

        return new CopiedSite(
            $domain,
            $this->manifest->mainDocumentRoot() ?? "/{$domain}/public_html",
            $this->manifest->homeDir(),
            $this->manifest->appPath(),
        );
    }
}
