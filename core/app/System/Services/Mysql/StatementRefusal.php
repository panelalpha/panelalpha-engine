<?php

namespace App\System\Services\Mysql;

use App\Exceptions\MysqlUserRefusedException;
use Illuminate\Database\QueryException;
use PDOException;

/** A statement on a MySQL user that sites-db refuses becomes a 422 naming the server's reason, never the password. */
final class StatementRefusal
{
    /**
     * @template T
     *
     * @param  callable(): T  $statement
     * @return T
     *
     * @throws MysqlUserRefusedException
     */
    public static function guard(callable $statement, string $what, string $password = ''): mixed
    {
        try {
            return $statement();
        } catch (PDOException $e) {
            throw new MysqlUserRefusedException("{$what} failed: ".self::serverReason($e, $password), 0);
        }
    }

    /** A query's message quotes its SQL with the bindings filled in, and the server's reason the statement it was sent from a syntax error on; neither is kept. */
    private static function serverReason(PDOException $e, string $password): string
    {
        $message = $e instanceof QueryException ? $e->getPrevious()?->getMessage() : $e->getMessage();
        $reason = preg_replace("/ near '.*/s", '', $message ?? 'the database server refused it.') ?? '';

        return $password === '' ? $reason : str_replace([$password, addslashes($password)], '[password]', $reason);
    }
}
