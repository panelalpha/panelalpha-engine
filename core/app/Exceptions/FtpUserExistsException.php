<?php

namespace App\Exceptions;

/** pure-ftpd refused to add a login because one by that name exists already. */
class FtpUserExistsException extends \RuntimeException
{
    public static function named(string $ftpUser): self
    {
        return new self("FTP login {$ftpUser} exists already.");
    }
}
