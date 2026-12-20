<?php

namespace App\Console\Commands\System;

use App\Lib\Project\ApiAccess;
use Illuminate\Console\Command;

/**
 * Hands every allowed project the address and CA it should use now, with the token it already has. An update runs it,
 * moving them to the local API; so may an operator after the engine's address or certificate changed.
 */
class ApiAccessRefreshCommand extends Command
{
    protected $signature = 'system:api-access:refresh';

    protected $description = 'Give projects allowed to use the Engine API their current address and CA, keeping their tokens';

    public function handle(): int
    {
        $tasks = (new ApiAccess)->refresh();
        if ($tasks === []) {
            $this->line('Every project allowed to use the Engine API already has its current address and CA.');

            return 0;
        }

        foreach ($tasks as $project => $task) {
            $this->line("{$project}: queued apply task {$task} with the current address and CA; its token stays.");
        }

        return 0;
    }
}
