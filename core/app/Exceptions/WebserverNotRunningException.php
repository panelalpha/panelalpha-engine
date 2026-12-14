<?php

namespace App\Exceptions;

/**
 * The webserver was reloaded and is not running afterwards, and one start did not bring it back: every site it serves
 * is down. The configuration is on disk and is read when the server starts. HTTP answers 503 with {@see self::CODE}.
 */
class WebserverNotRunningException extends \RuntimeException
{
    public const CODE = 'webserver_not_running';

    public function __construct(string $webserver, string $status)
    {
        parent::__construct("{$webserver} is not running after its reload, and starting it did not bring it back ("
            .trim($status).'). Every site it serves is down until it starts; the new configuration is written and is '
            .'read when it does.', 503);
    }
}
