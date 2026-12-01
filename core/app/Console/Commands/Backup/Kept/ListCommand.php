<?php

namespace App\Console\Commands\Backup\Kept;

use App\Lib\Backup\KeptBackupRetention;
use App\Lib\Backup\ManifestKey\HeldKeys;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\RecordedEncryption;
use App\Models\Backup as BackupRecord;
use Illuminate\Console\Command;

class ListCommand extends Command
{
    use KeptBackupLookup;

    protected $signature = 'backup:kept:list
        {--project= : Only the backups of the deleted project of this name}
        {--json : Print them as JSON}';

    protected $description = 'List the backups kept from deleted projects';

    public function handle(ManifestKeyring $keys): int
    {
        $query = BackupRecord::query()->kept()->with(['container', 'items'])
            ->orderByDesc('project_deleted_at')->orderByDesc('created_at')->orderByDesc('id');
        $project = $this->option('project');
        if (is_string($project) && $project !== '') {
            $query->where('username', $project);
        }
        $backups = $query->get();
        $held = HeldKeys::of($keys);

        if ($this->option('json')) {
            $this->line((string) json_encode($backups->map(fn (BackupRecord $b): array => self::row($b, $held))->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        if ($backups->isEmpty()) {
            $this->info('No backups kept from deleted projects.');

            return 0;
        }

        $this->table(
            ['ID', 'Project', 'Kind', 'Deleted', 'Expires', 'Container', 'Created', 'Size', 'Backup key'],
            $backups->map(fn (BackupRecord $b): array => [
                $b->id,
                $b->username,
                $b->project_kind ?? '-',
                $b->project_deleted_at?->format('Y-m-d H:i:s') ?? '-',
                KeptBackupRetention::expiresAt($b->project_deleted_at)?->format('Y-m-d H:i:s') ?? 'never',
                $b->container !== null ? $b->container->name.' (#'.$b->container->id.')' : '#'.$b->container_id,
                $b->created_at->format('Y-m-d H:i:s'),
                self::size($b),
                RecordedEncryption::label($b, $held),
            ])->all()
        );

        return 0;
    }

    /** @return array<string, mixed> */
    private static function row(BackupRecord $backup, HeldKeys $held): array
    {
        return [
            'id' => $backup->id,
            'project_username' => $backup->username,
            'project_kind' => $backup->project_kind,
            'project_deleted_at' => $backup->project_deleted_at?->toIso8601String(),
            'expires_at' => KeptBackupRetention::expiresAt($backup->project_deleted_at)?->toIso8601String(),
            'container_id' => $backup->container_id,
            'kind' => $backup->kind,
            'note' => $backup->note,
            'created_at' => $backup->created_at->toIso8601String(),
            'size_bytes' => (int) $backup->items->sum('size_bytes'),
            'encryption' => RecordedEncryption::of($backup, $held),
        ];
    }
}
