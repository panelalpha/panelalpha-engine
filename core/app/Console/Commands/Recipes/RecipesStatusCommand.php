<?php

namespace App\Console\Commands\Recipes;

use App\Lib\Deploy\Platform\RecipeSource\RecipeUpdater;
use App\Lib\Deploy\Platform\SourceRecipes;
use Illuminate\Console\Command;

class RecipesStatusCommand extends Command
{
    protected $signature = 'recipes:status';

    protected $description = 'Show where the app recipes come from and what the last download found';

    public function handle(): int
    {
        $updater = RecipeUpdater::fromConfig();
        $status = $updater->status();
        $store = $updater->store();

        $this->table(['Setting', 'Value'], [
            ['Download', $status['download'] ? 'on' : 'off'],
            ['Source', $status['url']],
            ['Branch', $status['branch']],
            ['Commit in use', $status['commit'] ?? '(none: the shipped recipes are used)'],
            ['Last check', $status['checked_at'] === null ? '(never)' : $status['checked_at'].' — '.$status['result']],
            ['Message', $status['message'] ?? '-'],
            ['Downloaded recipes', (string) $status['downloaded']],
            ['Left out', (string) $status['left_out']],
            ['Local recipes', $status['local'].' in '.$store->localDirectory()],
            ['Shipped recipes', $status['bundled'].' in '.SourceRecipes::defaultDirectory()],
        ]);

        $leftOut = $store->state()['left_out'] ?? [];
        if ($status['left_out'] > 0 && is_array($leftOut)) {
            $this->newLine();
            $this->line('<comment>Left out of the downloaded set:</comment>');
            foreach ($leftOut as $slug => $reason) {
                $this->line('  '.$slug.': '.(is_string($reason) ? $reason : ''));
            }
        }

        return self::SUCCESS;
    }
}
