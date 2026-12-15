<?php

namespace Tests\Support;

use PDO;

/**
 * A sites-db where another connection keeps a table of one database locked for longer than any caller waits, as an
 * open transaction, a long query or an import does. A statement on that database with a bounded wait times out with
 * the server's 1205 and changes nothing; one left with the server's own day-long wait is kept as run once the lock
 * is released, long after its caller stopped waiting. Every other statement runs at once.
 */
final class LockedTableSitesDb extends PDO
{
    /** @var list<string> */
    public array $ran = [];

    /** @var list<string> */
    public array $ranOnceTheLockWasReleased = [];

    /** @var list<int> seconds each bounded statement waited before it timed out */
    public array $waited = [];

    public function __construct(private readonly string $lockedDatabase)
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function exec(string $statement): int|false
    {
        if (! str_contains($statement, '`'.$this->lockedDatabase.'`')) {
            $this->ran[] = $statement;

            return 0;
        }

        if (preg_match('/^SET STATEMENT lock_wait_timeout=(\d+) FOR /', $statement, $bound) === 1) {
            $this->waited[] = (int) $bound[1];
            $timeout = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');
            $timeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];
            throw $timeout;
        }

        $this->ranOnceTheLockWasReleased[] = $statement;

        return 0;
    }
}
