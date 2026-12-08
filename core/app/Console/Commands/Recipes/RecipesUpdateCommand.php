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
        $line = self::summary($outcome);

        if ($outcome['result'] === RecipeUpdater::FAILED) {
            $this->error($line);

            return self::FAILURE;
        }
        $this->info($line);

        return self::SUCCESS;
    }

    /**
     * One line per run. The message may be git's own words, which end without a full stop, so each part is closed
     * before the next starts.
     *
     * @param  array{result: string, message: string, commit: ?string}  $outcome
     */
    public static function summary(array $outcome): string
    {
        $parts = ['Recipes: '.$outcome['result'], trim($outcome['message'])];
        if ($outcome['commit'] !== null) {
            $parts[] = 'In use: '.$outcome['commit'];
        }

        return implode(' ', array_map(
            static fn (string $part): string => preg_match('/[.!?]$/', $part) === 1 ? $part : $part.'.',
            array_filter($parts, static fn (string $part): bool => $part !== '')
        ));
    }
}
