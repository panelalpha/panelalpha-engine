<?php

namespace App\Console\Wizard\Sections;

use App\Console\Prompts\Screen;
use App\Console\Wizard\KeepsAReceipt;
use App\Console\Wizard\Section;
use App\Support\PgsqlFeature;
use App\System;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\note;
use function Laravel\Prompts\pause;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

/**
 * PostgreSQL databases for projects: off until the operator turns them on.
 * `pae pgsql:enable` and `pae pgsql:disable` do the same without a menu.
 */
class PgsqlSection implements Section
{
    use KeepsAReceipt;

    private PgsqlFeature $feature;

    public function __construct()
    {
        $this->feature = new PgsqlFeature(new System);
    }

    public static function key(): string
    {
        return 'pgsql';
    }

    public static function label(): string
    {
        return 'PostgreSQL — databases for projects';
    }

    public static function hint(): string
    {
        return 'Off by default. On, projects can create PostgreSQL databases and users like MySQL ones.';
    }

    public function run(bool $dryRun): int
    {
        while (true) {
            $enabled = $this->feature->enabled();
            $this->header($enabled);

            $options = $enabled
                ? ['disable' => 'Turn PostgreSQL off', 'check' => 'Check it again', 'back' => 'Back']
                : ['enable' => 'Turn PostgreSQL on', 'check' => 'Check it again', 'back' => 'Back'];

            switch ((string) select(label: 'What would you like to do?', options: $options, default: 'back')) {
                case 'enable':
                    $this->enable($dryRun);
                    break;

                case 'disable':
                    $this->disable($dryRun);
                    break;

                case 'check':
                    break;

                default:
                    return 0;
            }
        }
    }

    private function header(bool $enabled): void
    {
        $lines = [$enabled ? 'PostgreSQL:  on' : 'PostgreSQL:  off — every PostgreSQL API call and MCP tool is refused'];
        if ($enabled) {
            $lines[] = 'sites-pgsql: '.($this->feature->running() ? 'accepting connections' : 'not answering');
            $blockers = $this->feature->blockers();
            $lines[] = 'In use by:   '.($blockers === [] ? 'no project' : implode(', ', $blockers));
        }

        Screen::draw(self::label(), implode("\n", $lines));
    }

    private function enable(bool $dryRun): void
    {
        note("This starts sites-pgsql, a PostgreSQL server every project's PostgreSQL databases share.\n"
            .'It holds about 16 MB of memory while idle, more as databases are used.');
        if ($dryRun) {
            note('Dry run: pgsql would be added to COMPOSE_PROFILES and sites-pgsql started.', 'warning');
            pause('Press enter to carry on...');

            return;
        }
        if (! confirm('Turn PostgreSQL on?', default: true)) {
            return;
        }

        try {
            spin(fn () => $this->feature->enable(), 'Starting sites-pgsql...');
        } catch (Throwable $e) {
            warning('Could not turn it on: '.trim($e->getMessage()));
            pause('Press enter to carry on...');

            return;
        }

        $this->receipt[] = 'PostgreSQL is on: sites-pgsql is running and the PostgreSQL API is open.';
        note(end($this->receipt), 'info');
        pause('Press enter to carry on...');
    }

    private function disable(bool $dryRun): void
    {
        $blockers = $this->feature->blockers();
        if ($blockers !== []) {
            warning('PostgreSQL is still in use by '.implode(', ', $blockers).".\nDelete their PostgreSQL databases and users first.");
            pause('Press enter to carry on...');

            return;
        }
        if ($dryRun) {
            note('Dry run: sites-pgsql would be stopped and removed, and pgsql taken out of COMPOSE_PROFILES.', 'warning');
            pause('Press enter to carry on...');

            return;
        }
        if (! confirm('Turn PostgreSQL off? sites-pgsql is stopped; its data volume is kept.', default: false)) {
            return;
        }

        try {
            spin(fn () => $this->feature->disable(), 'Stopping sites-pgsql...');
        } catch (Throwable $e) {
            warning('Could not turn it off: '.trim($e->getMessage()));
            pause('Press enter to carry on...');

            return;
        }

        $this->receipt[] = 'PostgreSQL is off: sites-pgsql is stopped and the PostgreSQL API refuses every call.';
        note(end($this->receipt), 'info');
        pause('Press enter to carry on...');
    }
}
