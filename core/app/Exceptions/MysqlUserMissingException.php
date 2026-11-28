<?php

namespace App\Exceptions;

/** sites-db no longer has the account a project's MySQL user record names. */
class MysqlUserMissingException extends MysqlUserRefusedException
{
    public const CODE = 'mysql_user_missing';

    public function __construct(string $user)
    {
        parent::__construct("MySQL user '{$user}' no longer exists on the database server; delete it and create it again.");
    }
}
