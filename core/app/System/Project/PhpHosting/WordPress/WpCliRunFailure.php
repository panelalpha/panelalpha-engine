<?php

namespace App\System\Project\PhpHosting\WordPress;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * What a caller is told when WP-CLI could not be run at all. The process exception's own message is the engine's whole
 * command line (the root broker, the account's uid:gid, its memory limit), so it goes to the log only.
 */
final class WpCliRunFailure
{
    private const LOGGED_BYTES = 2000;

    public static function message(ExceptionInterface $e): string
    {
        Log::warning('WP-CLI could not be run: '.substr($e->getMessage(), 0, self::LOGGED_BYTES));

        return match (true) {
            $e instanceof ProcessStartFailedException => 'WP-CLI could not be started for this request: the system refused its command line, most likely because a value in it is too long.',
            $e instanceof ProcessTimedOutException => 'WP-CLI did not finish this request in time and was stopped.',
            default => 'WP-CLI could not run this request.',
        };
    }
}
