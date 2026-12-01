<?php

namespace App\Console\Commands\Backup\Stored;

use App\Console\Commands\Backup\Template\TemplateStore;
use App\Lib\Backup\Stored\ProjectBackupCatalog;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ListCommand extends Command
{
    use TemplateStore;

    protected $signature = 'backup:stored:list
        {--container= : Backup container id or name; the default one when omitted}
        {--project= : Only this project\'s backups}
        {--json : Print JSON}';

    protected $description = 'List the project backups a backup store holds, whichever engine wrote them';

    public function handle(ProjectBackupCatalog $catalog): int
    {
        $project = trim((string) $this->option('project'));
        try {
            $backups = $catalog->list($this->storeOrFail(), $project === '' ? null : $project);
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?? $e->getMessage());

            return 1;
        }
        if ($this->option('json')) {
            $this->line((string) json_encode($backups, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        if ($backups === []) {
            $this->info('No project backups with a manifest in this store.');

            return 0;
        }
        $this->table(['Project', 'Backup', 'Taken', 'Kind', 'Runtime', 'Holds', 'Size'], array_map(self::row(...), $backups));

        return 0;
    }

    /**
     * @param  array<string, mixed>  $backup
     * @return list<string>
     */
    private static function row(array $backup): array
    {
        return [
            (string) $backup['project'],
            (string) $backup['backup'],
            (string) ($backup['created_at'] ?? '-'),
            (string) ($backup['kind'] ?? ($backup['error'] ?? '-')),
            (string) ($backup['runtime'] ?? '-'),
            self::holds($backup['contents'] ?? null),
            self::bytes((int) $backup['size_bytes']),
        ];
    }

    private static function holds(mixed $contents): string
    {
        if (! is_array($contents)) {
            return '-';
        }

        return implode(' + ', array_keys(array_filter($contents))) ?: '-';
    }
}
