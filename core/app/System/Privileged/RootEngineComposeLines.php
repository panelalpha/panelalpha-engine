<?php

namespace App\System\Privileged;

/** sites-db and sites-pgsql commands as shell lines, for callers that pipe them. The root password stays in sites-db. */
final class RootEngineComposeLines
{
    private const AREA = 'compose';

    private const DATABASE = '/\A[A-Za-z_-][A-Za-z0-9_-]*\z/';

    private const TABLE = '/\A[A-Za-z0-9_$]+\z/';

    private const ACCOUNT = '/\A[A-Za-z0-9_-]+\z/';

    public function __construct(private readonly string $projectDirectory) {}

    /**
     * Dumped by an account sites-db makes for the dump and drops after it, granted only what a dump reads on $database. A
     * whole database comes with its routines, triggers and events.
     */
    public function sitesDbDump(string $database, ?string $table): string
    {
        return $this->line(__FUNCTION__, [self::database($database), $table === null ? '' : self::table($table)]);
    }

    /** Imported as $account, or an account sites-db makes when it is empty; every DEFINER is rewritten to it. */
    public function sitesDbCopy(string $from, string $to, ?string $table, string $account): string
    {
        return $this->line(__FUNCTION__, [
            self::database($from),
            self::database($to),
            $table === null ? '' : self::table($table),
            self::account($account),
        ]);
    }

    /** sitesDbCopy() of a dump taken from $from that the caller pipes in. */
    public function sitesDbRestoreCopy(string $from, string $to, string $account): string
    {
        return $this->line(__FUNCTION__, [self::database($from), self::database($to), self::account($account)]);
    }

    /** Dropped as sitesDbCopy() imports: as $account, or an account sites-db makes when it is empty, on $database alone. */
    public function sitesDbDropTable(string $database, string $table, string $account): string
    {
        return $this->line(__FUNCTION__, [self::database($database), self::table($table), self::account($account)]);
    }

    /** A plain dump without owners or grants, read as the database's load role set to its owner role. */
    public function sitesPgsqlDump(string $database): string
    {
        return $this->line(__FUNCTION__, [self::database($database)]);
    }

    /** The piped dump loaded as the database's owner role, into a database the caller emptied. */
    public function sitesPgsqlRestore(string $database): string
    {
        return $this->line(__FUNCTION__, [self::database($database)]);
    }

    /** sitesPgsqlDump() of $from loaded as sitesPgsqlRestore() loads it into $to, inside sites-pgsql. */
    public function sitesPgsqlCopy(string $from, string $to): string
    {
        return $this->line(__FUNCTION__, [self::database($from), self::database($to)]);
    }

    /** @param  list<string>  $values */
    private function line(string $action, array $values): string
    {
        return Root::actionLine(self::AREA, $action, [Arguments::path($this->projectDirectory), ...$values]);
    }

    private static function database(string $name): string
    {
        return self::matching(self::DATABASE, 'database', $name);
    }

    private static function table(string $name): string
    {
        return self::matching(self::TABLE, 'table', $name);
    }

    private static function account(string $name): string
    {
        if ($name === '') {
            return $name;
        }
        if (strtolower($name) === 'root') {
            throw InvalidArgument::of('import account', $name);
        }

        return self::matching(self::ACCOUNT, 'MySQL user', $name);
    }

    private static function matching(string $pattern, string $kind, string $value): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw InvalidArgument::of($kind, $value);
        }

        return $value;
    }
}
