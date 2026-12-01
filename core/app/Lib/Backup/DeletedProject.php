<?php

namespace App\Lib\Backup;

use App\Exceptions\ProblemException;
use App\Lib\Project\Create\CreateShape;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\CopiedFrom;
use App\System\Project\PhpHosting\CopiedSite;

/** A deleted project as {@see DeletedProjectSnapshot} wrote it onto a kept backup, its secrets decrypted. */
final readonly class DeletedProject implements CopiedFrom
{
    /**
     * @param  array<string, mixed>  $document  `deleted_project`
     * @param  array<string, mixed>  $details  the project row's details, read as getDetails() reads them
     */
    private function __construct(
        private array $document,
        private array $details,
    ) {}

    /**
     * @throws ProblemException 409 for a backup that does not record the project, or records it in a later format
     */
    public static function of(BackupRecord $record): self
    {
        $document = $record->deleted_project;
        if (! is_array($document) || ! is_array($document['project'] ?? null) || (int) ($document['version'] ?? 0) !== DeletedProjectSnapshot::VERSION) {
            throw ProblemException::conflict(
                'backup',
                'backup_without_project_record',
                'This backup does not record the project it was taken of in a form this engine reads, so it cannot be '
                    .'restored into a new project.',
            );
        }
        $details = is_array($document['project']['details'] ?? null) ? $document['project']['details'] : [];

        return new self($document, User::readDetails($details, self::nameIn($document)));
    }

    public function username(): string
    {
        return self::nameIn($this->document);
    }

    public function runsInContainers(): bool
    {
        return ($this->document['project_kind'] ?? null) === CreateShape::RUNTIME_CONTAINER;
    }

    /** The template it was created with, a container project whenever it ran in containers. */
    public function template(): ?string
    {
        $template = $this->runsInContainers() ? 'dind' : ($this->details['template'] ?? null);

        return is_string($template) && $template !== '' ? $template : null;
    }

    public function mysqlPrefix(): string
    {
        return (string) ($this->document['mysql_prefix'] ?? '');
    }

    /** @return list<string> */
    public function databases(): array
    {
        return array_map(static fn (array $row): string => (string) $row['database'], $this->rows('mysql_databases'));
    }

    /** @return list<string> */
    public function mysqlUsers(): array
    {
        return array_map(static fn (array $row): string => (string) $row['user'], $this->rows('mysql_users'));
    }

    /** @return array<string, string> database => privileges, as the server listed them for $user before the delete */
    public function grantsOf(string $user): array
    {
        $grants = $this->mysqlUser($user)['grants'] ?? null;

        return is_array($grants) ? array_map(strval(...), $grants) : [];
    }

    /** How $user signed in before the delete, null for a user the server no longer had then. */
    public function pluginOf(string $user): ?string
    {
        $plugin = $this->mysqlUser($user)['plugin'] ?? null;

        return is_string($plugin) ? $plugin : null;
    }

    public function ownsAppDatabase(): bool
    {
        return is_string($this->document['app_database'] ?? null);
    }

    /** @return array<string, mixed> */
    public function deploySnapshot(): array
    {
        return User::copiedDeploySnapshot($this->details);
    }

    /** The domain it answered on. */
    public function domain(): string
    {
        return (string) ($this->document['project']['domain'] ?? '');
    }

    /** Where it served its site, its home being $home. */
    public function site(string $home): CopiedSite
    {
        $project = $this->document['project'];
        $domain = (string) ($project['domain'] ?? '');
        $installPath = $project['app_path'] ?? null;

        return new CopiedSite(
            $domain,
            $this->mainDocumentRoot() ?? "/{$domain}/public_html",
            rtrim($home, '/'),
            is_string($installPath) && $installPath !== '' ? $installPath : null,
        );
    }

    public function uid(): ?int
    {
        return self::intOrNull($this->document['uid'] ?? null);
    }

    public function gid(): ?int
    {
        return self::intOrNull($this->document['gid'] ?? null);
    }

    public function homeDir(): string
    {
        return (string) ($this->document['home_dir'] ?? '');
    }

    public function appDatabase(): ?array
    {
        return AppDatabase::credentialsIn($this->details, $this->mysqlPrefix());
    }

    public function publicUrl(): ?string
    {
        $url = $this->document['public_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function details(): array
    {
        return $this->details;
    }

    public function appCredentials(): ?array
    {
        $stored = $this->details['app_credentials'] ?? null;

        return is_array($stored) && $stored !== [] ? $stored : null;
    }

    /** The main domain's document root, as the domain row answers it; null when it had no main domain. */
    private function mainDocumentRoot(): ?string
    {
        foreach ($this->rows('domains') as $row) {
            if (($row['type'] ?? null) !== 'main') {
                continue;
            }
            $root = $row['details']['document_root'] ?? null;

            return is_string($root) && $root !== '' ? $root : '/'.($row['domain'] ?? '').'/public_html';
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function mysqlUser(string $user): ?array
    {
        foreach ($this->rows('mysql_users') as $row) {
            if (($row['user'] ?? null) === $user) {
                return $row;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $key): array
    {
        $rows = $this->document[$key] ?? null;

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /** @param  array<string, mixed>  $document */
    private static function nameIn(array $document): string
    {
        return (string) ($document['project']['username'] ?? '');
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
