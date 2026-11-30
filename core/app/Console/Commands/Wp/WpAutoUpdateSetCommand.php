<?php

namespace App\Console\Commands\Wp;

use App\Http\Requests\Wp\WpAutoUpdateSetRequest;
use App\System\Project\PhpHosting\WordPress\Exception;
use App\System\Project\PhpHosting\WordPress\WordPress;

class WpAutoUpdateSetCommand extends WordPressCommand
{
    protected $signature = 'wordpress:auto-update:set
                            {core? : Core auto-update (off|on|minor)}
                            {plugins? : Auto-update of every plugin (off|on)}
                            {themes? : Auto-update of every theme (off|on)}
                            {--plugin=* : SLUG=on|off for one plugin, repeatable; not with the plugins argument}
                            {--theme=* : SLUG=on|off for one theme, repeatable; not with the themes argument}';

    protected $description = 'Set WordPress auto-updates for core, every plugin or theme, or single plugins and themes';

    protected function perform(WordPress $wordpress): mixed
    {
        $fields = array_filter([
            'core' => $this->argument('core'),
            'plugins' => $this->argument('plugins'),
            'themes' => $this->argument('themes'),
            'plugin_items' => $this->items('plugin'),
            'theme_items' => $this->items('theme'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        return $wordpress->autoUpdate()->set(WpAutoUpdateSetRequest::check($fields));
    }

    /** @return array<string, string> slug => on|off, from repeated --plugin / --theme SLUG=STATE */
    private function items(string $option): array
    {
        $items = [];
        foreach ((array) $this->option($option) as $pair) {
            $pair = (string) $pair;
            if (! str_contains($pair, '=')) {
                throw new Exception("--{$option} expects SLUG=on|off, got: {$pair}");
            }
            [$slug, $state] = explode('=', $pair, 2);
            $items[$slug] = $state;
        }

        return $items;
    }
}
