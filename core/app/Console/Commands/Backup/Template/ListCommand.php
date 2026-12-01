<?php

namespace App\Console\Commands\Backup\Template;

use App\Lib\Backup\Template\TemplateLibrary;
use Illuminate\Console\Command;

class ListCommand extends Command
{
    use TemplateStore;

    protected $signature = 'backup:template:list
        {--container= : Backup container id or name; the default one when omitted}
        {--json : Print JSON}';

    protected $description = 'List the templates in a backup store';

    public function handle(TemplateLibrary $library): int
    {
        $templates = $library->list($this->storeOrFail());
        if ($this->option('json')) {
            $this->line((string) json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        if ($templates === []) {
            $this->info('No templates in this store.');

            return 0;
        }

        $this->table(['Name', 'Complete', 'Size', 'Backup key'], array_map(
            static fn (array $template): array => [$template['name'], $template['complete'] ? 'yes' : 'no', self::bytes($template['size_bytes']), self::sealedWith($template['encryption'])],
            $templates,
        ));

        return 0;
    }

    /** @param  array{key_fingerprint: string, readable: bool}|null  $encryption */
    private static function sealedWith(?array $encryption): string
    {
        if ($encryption === null) {
            return '-';
        }

        return $encryption['key_fingerprint'].($encryption['readable'] ? '' : ' (not held)');
    }
}
