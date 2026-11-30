<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\System\Project as UserProject;
use Throwable;

/**
 * manifest.json: the project's settings and the backup's items with their checksums, uploaded last. It carries the
 * secrets the project holds, as the items carry its data.
 */
final class BackupManifest
{
    public const int VERSION = 1;

    public const string FILE = 'manifest.json';

    public const string TYPE = 'manifest';

    /** @param  list<ManifestSection>  $sections */
    public function __construct(
        private UserProject $project,
        private BackupRecord $record,
        private array $sections,
    ) {}

    public static function of(UserProject $project, BackupRecord $record): self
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
            new FtpSection,
            new SftpSection,
            new AccessSection,
            new WordPressSection,
        ]);
    }

    /** @return array{path: string, file: string, type: string, name: string} the entry the transfer uploads */
    public function write(string $stagingDir): array
    {
        $path = $stagingDir.self::FILE;
        $json = json_encode($this->document(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json."\n") === false) {
            throw new \RuntimeException('Failed to write the backup manifest: '.$path);
        }

        return ['path' => $path, 'file' => self::FILE, 'type' => self::TYPE, 'name' => self::TYPE];
    }

    /** @return array<string, mixed> */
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
