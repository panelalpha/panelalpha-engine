<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\ManifestKeysUnreadable;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\System\Project as UserProject;
use Throwable;

/**
 * manifest.json: the project's settings and the backup's items with their checksums, uploaded last. It carries the
 * secrets the project holds, sealed with the engine's backup key when one is set and plain otherwise.
 */
final class BackupManifest
{
    public const int VERSION = 1;

    public const string FILE = 'manifest.json';

    public const string TYPE = 'manifest';

    private ?string $sealedWith = null;

    /**
     * @param  list<ManifestSection>  $sections
     * @param  list<array<string, mixed>>|null  $items  the items as {@see items()} lists them, for a backup with no rows
     */
    public function __construct(
        private UserProject $project,
        private BackupRecord $record,
        private array $sections,
        private ?array $items = null,
        private ?ManifestKeyring $keys = null,
    ) {}

    /** @param  list<array<string, mixed>>|null  $items  null: the items recorded for $record */
    public static function of(UserProject $project, BackupRecord $record, ?array $items = null): self
    {
        return new self($project, $record, [
            new ProjectSection,
            new LimitsSection,
            new DomainsSection,
            new PhpSection,
            new CronSection,
            new EnvironmentSection,
            new DeploySection,
            new DatabasesSection,
            new PgsqlSection,
            new FtpSection,
            new SftpSection,
            new AccessSection,
            new WordPressSection,
        ], $items);
    }

    /**
     * @param  array<string, mixed>|null  $document  the {@see document()} already read, so it is not read twice
     * @return array{path: string, file: string, type: string, name: string} the entry the transfer uploads
     *
     * @throws ManifestKeysUnreadable when a backup key is stored that this engine can no longer read
     */
    public function write(string $stagingDir, ?array $document = null): array
    {
        $path = $stagingDir.self::FILE;
        $json = json_encode($this->sealed($document ?? $this->document()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json."\n") === false) {
            throw new \RuntimeException('Failed to write the backup manifest: '.$path);
        }

        return ['path' => $path, 'file' => self::FILE, 'type' => self::TYPE, 'name' => self::TYPE];
    }

    /** The fingerprint of the backup key the last {@see write()} sealed with; null when it wrote the secret values plain. */
    public function sealedWith(): ?string
    {
        return $this->sealedWith;
    }

    /** @return array<string, mixed> the manifest with its secret values in plain, as {@see write()} seals them */
    public function document(): array
    {
        $document = [
            'schema_version' => self::VERSION,
            'engine' => ['version' => (string) config('system.version')],
            'backup' => $this->backup(),
        ];
        $incomplete = [];
        foreach ($this->sections as $section) {
            try {
                $document[$section->name()] = $section->describe($this->project);
            } catch (Throwable $e) {
                $incomplete[] = ['section' => $section->name(), 'error' => $e->getMessage()];
            }
        }
        $document['items'] = $this->items();
        $document['incomplete'] = $incomplete;

        return $document;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed> $document with its secret values sealed with the current backup key; as it is without one
     */
    private function sealed(array $document): array
    {
        $key = ($this->keys ?? new ManifestKeyring)->current();
        $this->sealedWith = $key?->fingerprint();

        return $key === null ? $document : ManifestEncryption::seal($document, $key);
    }

    /** @return array<string, mixed> */
    private function backup(): array
    {
        return [
            'id' => $this->record->id,
            'kind' => $this->record->kind,
            'note' => $this->record->note,
            'contents' => $this->record->contents,
            'created_at' => $this->record->created_at->toIso8601ZuluString(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        return $this->items ?? $this->recordedItems();
    }

    /** @return list<array<string, mixed>> */
    private function recordedItems(): array
    {
        return BackupItem::query()
            ->where('backup_id', $this->record->id)
            ->orderBy('id')
            ->get()
            ->map(fn (BackupItem $item): array => [
                'file' => basename($item->remote_path),
                'size_bytes' => $item->size_bytes,
                ...($item->details ?? []),
            ])
            ->values()
            ->all();
    }
}
