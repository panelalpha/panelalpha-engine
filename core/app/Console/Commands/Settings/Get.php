<?php

namespace App\Console\Commands\Settings;

use App\Models\Setting;
use Illuminate\Console\Command;

class Get extends Command
{
    protected $signature = 'settings:get {name}';

    protected $description = 'Print a system setting; exits 1 when it is not set';

    public function handle(): int
    {
        /** @var string */
        $name = $this->argument('name');

        try {
            $value = Setting::get($name);
            if ($value === null && ! Setting::exists($name)) {
                $this->output->getErrorStyle()->writeln("Setting '{$name}' is not set.");

                return 1;
            }
            $this->output->writeln((string) $value);
        } catch (\Exception $e) {
            $this->error('[ERROR] '.$e->getMessage());

            return 1;
        }

        return 0;
    }
}
