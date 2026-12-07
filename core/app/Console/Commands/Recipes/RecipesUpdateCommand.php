<?php

namespace App\Console\Commands\Recipes;

use App\Lib\Deploy\Platform\RecipeSource\RecipeUpdater;
use Illuminate\Console\Command;

class RecipesUpdateCommand extends Command
{
    protected $signature = 'recipes:update
                            {--if-due : Only when the last check was a day ago or longer, as the scheduler runs it}';

    protected $description = 'Download the app recipes from the recipes repository when its branch moved';

    public function handle(): int
    {
        $outcome = RecipeUpdater::fromConfig()->run((bool) $this->option('if-due'));
        $line = sprintf('Recipes: %s. %s', $outcome['result'], $outcome['message']);
        if ($outcome['commit'] !== null) {
            $line .= ' In use: '.$outcome['commit'].'.';
        }

        if ($outcome['result'] === RecipeUpdater::FAILED) {
            $this->error($line);

            return self::FAILURE;
        }
        $this->info($line);

        return self::SUCCESS;
    }
}
