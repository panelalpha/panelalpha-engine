<?php

namespace App\Console\Commands\Backup\Template;

use App\Lib\Backup\Template\TemplateLibrary;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ShowCommand extends Command
{
    use TemplateStore;

    protected $signature = 'backup:template:show
        {name : Template name}
        {--container= : Backup container id or name; the default one when omitted}
        {--json : Print the whole template, its manifest included}';

    protected $description = 'Show a template in a backup store, with its manifest checked';

    public function handle(TemplateLibrary $library): int
    {
        try {
            $template = $library->find($this->storeOrFail(), (string) $this->argument('name'));
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?? $e->getMessage());

            return 1;
        }
        if ($this->option('json')) {
            $this->line((string) json_encode($template->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        $manifest = $template->manifest;
        $wordPress = $manifest->wordPress();
        $this->line('Template:    '.$this->argument('name'));
        $this->line('Container:   #'.$template->location->container->id);
        $this->line('Written:     '.($manifest->createdAt() ?? '-'));
        $this->line('From:        '.$manifest->username().' ('.$manifest->runtime().')');
        $this->line('Size:        '.self::bytes($template->sizeBytes()));
        $this->line('WordPress:   '.($wordPress === [] ? 'no' : ($wordPress['version'] ?? 'yes')));
        $this->line('WooCommerce: '.($wordPress['woocommerce']['version'] ?? '-'));
        $this->line('Missing:     '.($template->missing() === [] ? 'none' : implode(', ', $template->missing())));
        $this->line('Secrets:     '.self::secrets($manifest->encryption()));
        $this->line('');
        $this->table(['File', 'Type', 'Size'], array_map(
            static fn (array $item): array => [$item['file'], $item['type'], self::bytes($item['size_bytes'])],
            $manifest->items(),
        ));

        return 0;
    }
}
