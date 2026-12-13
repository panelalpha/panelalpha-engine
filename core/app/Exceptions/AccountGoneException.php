<?php

namespace App\Exceptions;

use App\System\Privileged;

/**
 * The root broker refused a command because the project's Linux account is no longer on the host: a delete removed
 * it while the request that ran the command was still going.
 */
class AccountGoneException extends \RuntimeException
{
    public static function means(string $output): bool
    {
        return Privileged::refusedForGoneAccount($output);
    }
}
