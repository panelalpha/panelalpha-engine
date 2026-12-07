<?php

namespace App\System\Services\Mysql;

use App\Exceptions\NotFoundException;
use App\Jobs\ImportMysqlDatabase;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System\Privileged;
use App\System\Services\Mysql;

/**
 * Loads a plain SQL dump from the project home into one of the project's databases. The file is read as the project's
 * Linux account and imported as its {@see SsoAccount}, so the dump reaches nothing either cannot reach.
 */
class DatabaseImporter
{
    public function __construct(
        private readonly Mysql $mysql,
        private readonly SsoAccount $account,
    ) {}

    /** Queue the import and return its task. */
    public static function queue(User $user, MysqlDatabase $database, string $file): Task
    {
        $task = Task::start(
            jobType: ImportMysqlDatabase::class,
            queue: 'default',
            username: $user->username,
            details: [
                'action' => 'mysql_database_import',
                'database' => $database->database,
                'file' => $file,
            ],
        );
        ImportMysqlDatabase::dispatch($user->username, $database->database, $file)->attachTask($task);

        return $task;
    }

    /** The queued import: the project and its database are looked up again, since either may be gone by now. */
    public function importByName(string $username, string $database, string $file): void
    {
        $user = User::findByUsername($username)
            ?? throw new NotFoundException("Project '{$username}' not found.", User::class);
        /** @var ?MysqlDatabase $row */
        $row = $user->mysqlDatabases()->getQuery()->where('database', $database)->first();
        if ($row === null) {
            throw new NotFoundException("MySQL database '{$database}' not found.", MysqlDatabase::class);
        }

        $this->import($user, $row, $file);
    }

    /**
     * $file is the regular file the dump resolved to inside the home; the read refuses it if a link has taken its
     * place since, and a DEFINER in the dump becomes the SSO account, so nothing it creates runs as anyone else.
     */
    public function import(User $user, MysqlDatabase $database, string $file): void
    {
        Mysql::assertDatabaseName($database->database);
        [$uid, $gid] = $user->linuxIds();
        $read = Privileged::account()->readRegularFile($uid, $gid, $file);
        $account = new ImportAccount($this->account->provision($user));

        $this->mysql->importInto(
            $database->database,
            implode(' ', array_map('escapeshellarg', $read)),
            $account,
        );
    }
}
