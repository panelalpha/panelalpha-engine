<?php

namespace App\Jobs;

use App\Support\JobBudget;
use App\System;
use App\System\Services\Webserver\Openlitespeed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Removes the config copies OpenLiteSpeed writes a moment after `lswsctrl` has returned, which the cleanup right
 * after the restart can miss. Only the copies go: the paths are OpenLiteSpeed's own config tree, whichever webserver
 * runs now.
 */
class RemoveOpenlitespeedConfigBackups implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const DELAY_SECONDS = 5;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(System $system): void
    {
        (new Openlitespeed($system))->removeConfigBackups();
    }
}
