<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Services\Mysql\DatabaseRenamer;
use RuntimeException;
use Throwable;

/**
 * Renames one of a project's MySQL databases. When the site's WordPress runs on it, DB_NAME in wp-config.php is set to
 * the new name; a wp-config.php that cannot be changed gives the database its old name back.
 */
final class SiteDatabaseRename
{
    public function __construct(
        private readonly DatabaseRenamer $renamer,
        private readonly SiteDatabase $site,
    ) {}

    public function rename(User $user, MysqlDatabase $database, string $newName): void
    {
        $oldName = $database->database;
        $runsTheSite = $this->site->nameOf($user) === $oldName;

        $this->renamer->rename($user, $database, $newName);

        if ($runsTheSite) {
            $this->pointSiteAt($newName, $oldName, $user, $database);
        }
    }

    private function pointSiteAt(string $newName, string $oldName, User $user, MysqlDatabase $database): void
    {
        try {
            $this->site->pointAt($user, $newName);
        } catch (Throwable $e) {
            $this->renamer->rename($user, $database, $oldName);

            throw new RuntimeException(
                "The site's wp-config.php could not be pointed at '{$newName}', so the database keeps the name '{$oldName}': {$e->getMessage()}",
                0,
                $e,
            );
        }
    }
}
