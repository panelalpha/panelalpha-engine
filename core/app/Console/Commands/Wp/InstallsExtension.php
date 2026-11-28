<?php

namespace App\Console\Commands\Wp;

use App\System\Project\PhpHosting\WordPress\WordPress;
use Illuminate\Support\Facades\Validator;

/** A plugin or theme install from a slug, --url or --file, checked by the same rules as the API body. */
trait InstallsExtension
{
    /**
     * @param  'plugin'|'theme'  $kind
     * @param  array<string, mixed>  $rules  the API request's rules
     * @return array<string, string|null>
     */
    protected function installExtension(WordPress $wordpress, string $kind, array $rules): array
    {
        $from = array_filter([
            'slug' => $this->argument('slug'),
            'url' => $this->option('url'),
            'file' => $this->option('file'),
        ], static fn (mixed $value): bool => is_string($value) && $value !== '');
        $validated = Validator::make($from, array_intersect_key($rules, array_flip(['slug', 'url', 'file'])))->validate();

        return $wordpress->installExtension($kind, $validated, (bool) $this->option('force'));
    }
}
