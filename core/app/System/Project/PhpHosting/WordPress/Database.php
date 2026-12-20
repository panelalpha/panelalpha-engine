<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\System\Services\Mysql\DroppedDatabases;

/**
 * Named database operations for a PHP hosting WordPress install: `wp db export|import` on the install's own database
 * (table prefix and credentials from wp-config), never MySQL users or databases through the engine account API.
 */
final class Database
{
    /** A statement the MySQL or MariaDB client reports as rejected, one per line of its output. */
    public const REJECTED_STATEMENT_PATTERN = '/^ERROR \d{4}\b.*$/m';

    /** Rejected statements named in an import failure; the rest are only counted. */
    private const REJECTED_STATEMENTS_SHOWN = 5;

    /**
     * A consistent dump that neither takes nor replays LOCK TABLES, which a WordPress database user need not hold:
     * one transaction snapshot of the InnoDB tables, and no LOCK TABLES statements written around the inserts.
     */
    private const LOCK_FREE_DUMP = ['--single-transaction', '--skip-add-locks'];

    /** The MySQL client option `wp db import` passes on that stops a dump from reading a file of the client's host. */
    public const NO_LOCAL_INFILE = '--local-infile=OFF';

    /** The field a file outside the project is refused on. */
    private const FILE_FIELD = 'file';

    /** @param  ?DroppedDatabases  $dropped  the project's databases on the engine's MySQL server an import may drop */
    public function __construct(
        private WpCli $cli,
        private ?DroppedDatabases $dropped = null,
    ) {}

    /**
     * @param  list<string>  $tables  only these tables; [] = every table of the install
     * @return array{file: string, message: string}
     */
    public function export(string $file, array $tables = []): array
    {
        $file = $this->cli->writableProjectFile(self::FILE_FIELD, WpCli::positional($file));
        $args = ['db', 'export', $file, ...self::LOCK_FREE_DUMP];
        if ($tables !== []) {
            $args[] = '--tables='.implode(',', $tables);
        }
        $args[] = '--exec='.self::ownerOnlyCode($file);
        $result = $this->cli->runOrFail($args);

        return [
            'file' => $file,
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * PHP that WP-CLI runs before `db export`, in the same process: the dump is readable and writable by its writer
     * only. mysqldump writes straight into the file, so a file already there is set aside and put back when the
     * export fails (or what it wrote is removed when there was none). `after_invoke` runs only when the command
     * returned; a failure exits before it.
     */
    private static function ownerOnlyCode(string $file): string
    {
        return sprintf(
            'umask(0077); if (is_file(%1$s) && ! @chmod(%1$s, 0600)) { WP_CLI::error(%2$s); }'
            .' $paExportKept = null; $paExportDone = false;'
            .' if (is_file(%1$s)) { $paExportKept = %1$s . ".pa-export-" . getmypid();'
            .' if (! @rename(%1$s, $paExportKept)) { WP_CLI::error(%3$s . (error_get_last()["message"] ?? "")); } }'
            .' WP_CLI::add_hook("after_invoke:db export", static function () use (&$paExportDone): void { $paExportDone = true; });'
            .' register_shutdown_function(static function () use (&$paExportDone, $paExportKept): void {'
            .' if ($paExportDone) { if ($paExportKept !== null) { @unlink($paExportKept); } return; }'
            .' if ($paExportKept !== null) { @rename($paExportKept, %1$s); } else { @unlink(%1$s); } });',
            var_export($file, true),
            var_export("Could not make {$file} private to its owner, so nothing was exported to it. Choose a file that does not exist yet.", true),
            var_export("Could not set the previous {$file} aside, so nothing was exported to it: ", true),
        );
    }

    /**
     * The install is resolved first, so a project without one is refused before its databases are looked up. The
     * install's MySQL user holds DROP on its database, so a dump's DROP DATABASE removes one the engine still lists.
     *
     * @return array{file: string, message: string}
     */
    public function import(string $file): array
    {
        $file = $this->projectFile($file);
        $this->cli->mergePath([]);
        $present = $this->dropped?->present();
        try {
            // `--local-infile=OFF` goes to the MySQL client (WP-CLI drops a `0` as empty): a dump's `LOAD DATA LOCAL INFILE
            // '/etc/passwd'` loaded a file of the container it runs in into a table. A dump carries its rows only.
            $result = $this->cli->runOrFail(['db', 'import', $file, '--exec='.self::refuseNonSqlCode($file).self::removeDefinerCode($file), self::NO_LOCAL_INFILE]);
            $this->refuseRejectedStatements($file, $result['stderr']);
        } finally {
            $this->makeDroppedAgain($present);
        }

        return [
            'file' => $file,
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * @param  ?list<string>  $present
     *
     * @throws Exception naming the databases the dump dropped
     */
    private function makeDroppedAgain(?array $present): void
    {
        if ($this->dropped === null || $present === null) {
            return;
        }
        try {
            $this->dropped->makeAgain($present);
        } catch (\RuntimeException $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Held inside the project ({@see WpCli::projectFile()}), so neither export nor import touches a file of the host or
     * of WP-CLI's container.
     */
    private function projectFile(string $file): string
    {
        return $this->cli->projectFile(self::FILE_FIELD, WpCli::positional($file));
    }

    /**
     * WP-CLI imports with `mysql -e "SOURCE file"`, and the client goes on past a statement MySQL rejects and still exits
     * 0, so WP-CLI reports success. The client's own error lines are what tell.
     */
    private function refuseRejectedStatements(string $file, string $stderr): void
    {
        $count = preg_match_all(self::REJECTED_STATEMENT_PATTERN, $stderr, $matches);
        if ($count === 0 || $count === false) {
            return;
        }

        $shown = array_slice($matches[0], 0, self::REJECTED_STATEMENTS_SHOWN);
        $more = $count > count($shown) ? "\n...and ".($count - count($shown)).' more.' : '';

        throw new Exception(
            "MySQL rejected {$count} statement(s) in {$file}, so it was not fully imported and the "
                ."database may hold part of it:\n".implode("\n", $shown).$more,
        );
    }

    /** The statements a dump starts with once its comments are skipped, or an executable `/*!` comment. */
    public const SQL_START = '~\A(?:/\*|(?:SET|CREATE|DROP|INSERT|REPLACE|LOCK|UNLOCK|USE|ALTER|START|BEGIN|COMMIT|DELIMITER|UPDATE|DELETE|TRUNCATE|SELECT|GRANT|RENAME)\b)~i';

    /** Leading whitespace, `--` and `#` line comments, and closed block comments that are not executable. */
    public const LEADING_COMMENTS = '~\A(?:\s+|--[^\n]*(?:\n|\z)|#[^\n]*(?:\n|\z)|/\*(?!!)[\s\S]*?\*/)*~';

    /**
     * PHP that WP-CLI runs before `db import`, as the file's reader: a compressed, binary, UTF-16 or plain-text file that
     * is not SQL is refused, named for what it is, before anything is written. MySQL ran such a file statement by
     * statement and left the database with whatever it took before its first error (a `.sql.gz` among them), and the
     * client's echo of the bytes made the refusal a 500. Only the first 64 KB are read; a dump that starts as SQL and
     * goes wrong later is still MySQL's to refuse. Plain PHP, for whichever PHP runs WP-CLI.
     */
    private static function refuseNonSqlCode(string $sqlFile): string
    {
        $named = static fn (string $what): string => var_export("{$sqlFile} {$what}, so it was not imported and the database is unchanged.", true);

        return sprintf(
            '$paSqlHead = @file_get_contents(%1$s, false, null, 0, 65536);'
            .' if ($paSqlHead === false) { WP_CLI::error(%2$s); }'
            .' if (strncmp($paSqlHead, "\x1f\x8b", 2) === 0) { WP_CLI::error(%3$s); }'
            .' if (strncmp($paSqlHead, "PK\x03\x04", 4) === 0 || strncmp($paSqlHead, "BZh", 3) === 0 || strncmp($paSqlHead, "\xfd7zXZ\x00", 6) === 0) { WP_CLI::error(%4$s); }'
            .' if (strncmp($paSqlHead, "\xff\xfe", 2) === 0 || strncmp($paSqlHead, "\xfe\xff", 2) === 0) { WP_CLI::error(%5$s); }'
            .' if (strpos($paSqlHead, "\0") !== false) { WP_CLI::error(%6$s); }'
            .' $paSqlText = (string) preg_replace(%8$s, "", (string) preg_replace("/\\A\xef\xbb\xbf/", "", $paSqlHead));'
            .' if ($paSqlText !== "" && preg_match(%9$s, $paSqlText) !== 1) { WP_CLI::error(%7$s); }',
            var_export($sqlFile, true),
            $named('could not be read'),
            $named('is gzip-compressed: unpack it (gunzip) and import the .sql file inside'),
            $named('is a compressed archive (zip, bzip2 or xz): unpack it and import the .sql file inside'),
            $named('is UTF-16 text: save it as UTF-8 and import it again'),
            $named('holds binary data, not SQL text: export the database as a .sql dump and import that'),
            $named('does not start with a SQL statement (such as SET, CREATE, DROP or INSERT), so it is not a SQL dump'),
            var_export(self::LEADING_COMMENTS, true),
            var_export(self::SQL_START, true),
        );
    }

    /**
     * The DEFINER=`user`@`host` clauses taken out before an import (an absent MySQL user fails it): only on a line that
     * starts with `CREATE` or a `/*!` versioned comment, where mysqldump writes them for views, triggers, routines and
     * events. A row's data (an INSERT line) is never touched: the old sed over the whole file cut everything from
     * `DEFINER=` to the next comment end out of stored text, and the import reported success.
     */
    public const DEFINER_SED = '/^(CREATE|\/\*!)/s/DEFINER *= *(`[^`]*`|\'[^\']*\'|[^ @*]+)@(`[^`]*`|\'[^\']*\'|[^ *]+) ?//g';

    /** A line {@see DEFINER_SED} changes, for grep -E: a dump with none is imported as it is, without a copy. */
    public const DEFINER_LINE = '^(CREATE|/\*!).*DEFINER *= *(`[^`]*`|\'[^\']*\'|[^ @*]+)@(`[^`]*`|\'[^\']*\'|[^ *]+)';

    /**
     * PHP that WP-CLI runs before `db import`, in its process, as the file's reader. A file with DEFINER clauses
     * ({@see DEFINER_LINE}) is set aside and the import reads a stripped copy under its name; the original is put back
     * when the run ends, so the customer's dump stays as uploaded. The import stops if the file cannot be set aside.
     *
     * @see removeDefinerFromSqlFile() of app-lite's AbstractDatabase, which strips the same clauses
     */
    private static function removeDefinerCode(string $sqlFile): string
    {
        $refusal = var_export("Could not remove the DEFINER clauses from {$sqlFile}, so it was not imported: ", true);

        return sprintf(
            '$paDefinerFile = %1$s;'
            .' exec(%2$s, $paDefinerOutput, $paDefinerStatus);'
            .' if ($paDefinerStatus === 0) {'
            .' $paDefinerKept = $paDefinerFile . ".pa-definer-" . getmypid();'
            .' if (! @rename($paDefinerFile, $paDefinerKept)) { WP_CLI::error(%3$s . (error_get_last()["message"] ?? "the file could not be set aside.")); }'
            .' register_shutdown_function(static function () use ($paDefinerFile, $paDefinerKept): void { @rename($paDefinerKept, $paDefinerFile); });'
            .' $paDefinerOutput = [];'
            .' exec("sed -E " . escapeshellarg(%4$s) . " " . escapeshellarg($paDefinerKept) . " 2>&1 > " . escapeshellarg($paDefinerFile), $paDefinerOutput, $paDefinerStatus);'
            .' if ($paDefinerStatus !== 0) { WP_CLI::error(%3$s . trim(implode("\n", $paDefinerOutput))); }'
            .' }',
            var_export($sqlFile, true),
            var_export('grep -qE '.escapeshellarg(self::DEFINER_LINE).' -- '.escapeshellarg($sqlFile).' 2>/dev/null', true),
            $refusal,
            var_export(self::DEFINER_SED, true),
        );
    }
}
