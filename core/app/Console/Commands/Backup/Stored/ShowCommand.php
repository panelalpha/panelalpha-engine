<?php

namespace App\Console\Commands\Backup\Stored;

use App\Console\Commands\Backup\Template\TemplateStore;
use App\Lib\Backup\Stored\ProjectBackupCatalog;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ShowCommand extends Command
{
    use TemplateStore;

    protected $signature = 'backup:stored:show
        {project : The name the project had on the engine that wrote the backup}
        {backup : The backup\'s id on that engine}
        {--container= : Backup container id or name; the default one when omitted}
        {--json : Print the whole backup, its manifest included}';

    protected $description = 'Show a project backup in a backup store, with its manifest checked';

    public function handle(ProjectBackupCatalog $catalog): int
    {
        try {
            $stored = $catalog->find($this->storeOrFail(), (string) $this->argument('project'), (string) $this->argument('backup'));
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?? $e->getMessage());

            return 1;
        }
        if ($this->option('json')) {
            $this->line((string) json_encode([...$stored->toArray(), ...$stored->summary()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        $manifest = $stored->manifest;
        $wordPress = $manifest->wordPress();
        $this->line('Backup:      '.$stored->name());
        $this->line('Container:   #'.$stored->location->container->id);
        $this->line('Taken:       '.($manifest->createdAt() ?? '-').' ('.$manifest->kind().')');
        $this->line('Runtime:     '.$manifest->runtime());
        $this->line('Domain:      '.($manifest->mainDomain() ?? $manifest->domain()));
        $this->line('Size:        '.self::bytes($stored->sizeBytes()));
        $this->line('WordPress:   '.($wordPress === [] ? 'no' : ($wordPress['version'] ?? 'yes')));
        $this->line('Missing:     '.($stored->missing() === [] ? 'none' : implode(', ', $stored->missing())));
        $this->line('Secrets:     '.self::secrets($manifest->encryption()));
        $this->line('Restorable:  '.($stored->refusal() === null ? 'yes' : 'no: '.$stored->refusal()['message']));
        $this->line('');
        $this->table(['File', 'Type', 'Size'], array_map(
            static fn (array $item): array => [$item['file'], $item['type'], self::bytes($item['size_bytes'])],
            $manifest->items(),
        ));

        return 0;
    }
}
