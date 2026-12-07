<?php

namespace App\Console\Wizard\Sections;

use App\Console\Prompts\Screen;
use App\Console\Wizard\KeepsAReceipt;
use App\Console\Wizard\Section;
use App\Lib\Deploy\Platform\RecipeSource\RecipeSourceSettings;
use App\Lib\Deploy\Platform\RecipeSource\RecipeUpdater;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\note;
use function Laravel\Prompts\pause;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Where the engine downloads its app recipes from, saved through {@see RecipeSourceSettings}, which the API uses too.
 */
class RecipesSection implements Section
{
    use KeepsAReceipt;

    private RecipeSourceSettings $settings;

    public function __construct(?RecipeSourceSettings $settings = null)
    {
        $this->settings = $settings ?? new RecipeSourceSettings;
    }

    public static function key(): string
    {
        return 'recipes';
    }

    public static function label(): string
    {
        return 'App recipes — where the engine downloads them from';
    }

    public static function hint(): string
    {
        return 'The daily recipe download: on or off, repository and branch.';
    }

    public function run(bool $dryRun): int
    {
        while (true) {
            $this->header();

            switch ((string) select(
                label: 'What would you like to change?',
                options: [
                    'download' => sprintf('%-12s %s', 'Download', $this->settings->enabled() ? 'on' : 'off'),
                    'source' => sprintf('%-12s %s', 'Repository', $this->settings->source()),
                    'branch' => sprintf('%-12s %s', 'Branch', $this->settings->branch()),
                    'back' => 'Back',
                ],
                default: 'download',
                hint: 'A recipe in storage/recipes/local/ is the operator\'s own and always wins.',
            )) {
                case 'download':
                    $this->toggle($dryRun);
                    break;

                case 'source':
                    $this->change('source', 'Recipes repository (http or https Git URL)', $this->settings->source(),
                        static fn (string $v): ?string => RecipeSourceSettings::validSource($v) ? null : 'An http or https Git URL with no credentials in it.', $dryRun);
                    break;

                case 'branch':
                    $this->change('branch', 'Branch', $this->settings->branch(),
                        static fn (string $v): ?string => RecipeSourceSettings::validBranch($v) ? null : 'A plain Git branch name.', $dryRun);
                    break;

                default:
                    return 0;
            }
        }
    }

    private function header(): void
    {
        try {
            $status = RecipeUpdater::fromConfig()->status();
        } catch (Throwable) {
            $status = null;
        }

        Screen::draw(self::label(), $status === null ? 'The recipe store could not be read.' : implode("\n", [
            sprintf('In use:      %s', $status['commit'] === null ? 'the recipes the engine ships' : $status['downloaded'].' downloaded recipes at '.substr($status['commit'], 0, 12)),
            sprintf('Last check:  %s', $status['checked_at'] === null ? 'never' : $status['checked_at'].' — '.$status['result'].': '.$status['message']),
            sprintf('Local:       %d recipe(s) of your own', $status['local']),
        ]));
    }

    private function toggle(bool $dryRun): void
    {
        $on = $this->settings->enabled();
        note($on
            ? 'Turning this off stops using the downloaded recipes at once; the ones the engine ships and your own remain.'
            : 'Turning this on downloads the recipes within the hour, or now with `pae recipes:update`.');
        if (! confirm(label: $on ? 'Stop downloading recipes?' : 'Start downloading recipes?', default: false)) {
            return;
        }
        $this->write(['download' => ! $on], sprintf('Recipe download is now %s.', $on ? 'OFF' : 'ON'), $dryRun);
    }

    /** @param  callable(string): ?string  $problem */
    private function change(string $field, string $label, string $current, callable $problem, bool $dryRun): void
    {
        $value = trim(text(label: $label, default: $current, hint: 'Empty puts back the default.', validate: static fn (string $v): ?string => trim($v) === '' ? null : $problem(trim($v))));
        $stored = $value === '' ? null : $value;
        $this->write($field === 'source' ? ['source' => $stored] : ['branch' => $stored], sprintf('Recipe %s is now %s.', $field, $value === '' ? 'the default' : $value), $dryRun);
    }

    /** @param  array{download?: ?bool, source?: ?string, branch?: ?string}  $changes */
    private function write(array $changes, string $said, bool $dryRun): void
    {
        if ($dryRun) {
            note('Dry run: '.$said, 'warning');
            pause('Press enter to carry on...');

            return;
        }
        try {
            $this->settings->set($changes);
        } catch (Throwable $e) {
            error($e->getMessage());
            pause('Press enter to carry on...');

            return;
        }
        $this->receipt[] = $said;
        note($said, 'info');
        pause('Press enter to carry on...');
    }
}
