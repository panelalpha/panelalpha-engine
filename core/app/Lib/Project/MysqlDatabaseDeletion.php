<?php

namespace App\Lib\Project;

use App\Exceptions\MysqlDatabaseInUseException;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\SsoAccount;

/** MySQL keeps a grant on a dropped database and applies it to the next database created under that name. */
class MysqlDatabaseDeletion
{
    /**
     * A drop waiting on another connection's lock is given up within the caller's timeout instead of landing later.
     *
     * @throws MysqlDatabaseInUseException
     */
    public function delete(User $user, MysqlDatabase $db): void
    {
        $mysql = app(System::class)->mysql();
        $mysql->databases()->waitingForLocksAtMost(Databases::CLIENT_LOCK_WAIT_SECONDS)->deleteDatabase($db->database);
        foreach ($user->mysqlUsers as $dbuser) {
            $mysql->privileges()->revokeAllOnDatabase($dbuser->user, $db->database);
        }
        $mysql->privileges()->revokeAllOnDatabase(SsoAccount::nameFor($user), $db->database);
        $db->delete();
    }
}
