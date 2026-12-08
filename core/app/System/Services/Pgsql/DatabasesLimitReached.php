<?php

namespace App\System\Services\Pgsql;

/** Refused: the project already has as many PostgreSQL databases as its `pgsql_databases_limit` allows. */
class DatabasesLimitReached extends \RuntimeException
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct("PostgreSQL databases limit of {$limit} reached.");
    }
}
