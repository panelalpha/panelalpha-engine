<?php

namespace App\Exceptions;

/** Another connection held a lock on one of the database's tables for longer than the statement may wait; nothing changed. */
class MysqlDatabaseInUseException extends \RuntimeException
{
    public const CODE = 'mysql_database_in_use';

    public function __construct(string $database, int $waitedSeconds, ?\Throwable $previous = null)
    {
        parent::__construct(
            "MySQL database '{$database}' is in use: another connection kept one of its tables locked for over "
                ."{$waitedSeconds} s, so nothing was changed. Try again once that connection has finished.",
            409,
            $previous,
        );
    }
}
