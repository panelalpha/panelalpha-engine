<?php

namespace App\Console\Commands\Backup\Kept;

use App\Lib\Backup\KeptBackupRetention;
use App\Lib\Backup\ManifestKey\HeldKeys;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\RecordedEncryption;
use App\Models\BackupItem;
use Illuminate\Console\Command;

class ShowCommand extends Command
{
    use KeptBackupLookup;

    protected $signature = 'backup:kept:show {backup : Kept backup id}';

    protected $description = 'Show a backup kept from a deleted project, and its items';

    public function handle(ManifestKeyring $keys): int
    {
        $backup = $this->keptOrFail((string) $this->argument('backup'));
        $container = $backup->container;

        $this->line('Backup ID:   '.$backup->id);
        $this->line('Project:     '.$backup->username.' (deleted)');
        $this->line('Kind:        '.($backup->project_kind ?? '-'));
        $this->line('Deleted:     '.($backup->project_deleted_at?->format('Y-m-d H:i:s') ?? '-'));
        $this->line('Expires:     '.(KeptBackupRetention::expiresAt($backup->project_deleted_at)?->format('Y-m-d H:i:s') ?? 'never'));
        $this->line('Container:   '.($container !== null ? $container->name.' (#'.$container->id.')' : '#'.$backup->container_id));
        $this->line('Created:     '.$backup->created_at->format('Y-m-d H:i:s'));
        $this->line('Size:        '.self::size($backup));
        $this->line('Backup key:  '.RecordedEncryption::label($backup, HeldKeys::of($keys)));
        if ($backup->note !== null) {
            $this->line('Note:        '.$backup->note);
        }
        if ($backup->error !== null) {
            $this->line('Error:       '.$backup->error);
        }

        $this->line('');
        $this->table(
            ['ID', 'Remote path', 'Size', 'Type', 'Name'],
            $backup->items->map(fn (BackupItem $item): array => [
                $item->id,
                $item->remote_path,
                $item->size_bytes,
                $item->details['type'] ?? '-',
                $item->details['name'] ?? '-',
            ])->all()
        );

        return 0;
    }
}
