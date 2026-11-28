<?php

namespace App\Exceptions;

/** sites-db refused a statement on a MySQL user; the message is its reason and never holds the password. */
class MysqlUserRefusedException extends \RuntimeException
{
    public const CODE = 'mysql_user_refused';

    public const FIELD = 'dbuser';

    public function asProblem(): ProblemException
    {
        return ProblemException::one(self::FIELD, static::CODE, $this->getMessage());
    }
}
