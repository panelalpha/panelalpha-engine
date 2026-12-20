<?php

namespace App\System\Services\Mysql;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Services\Mysql;
use RuntimeException;

/**
 * A dump imported as a user that holds DROP on a database can run DROP DATABASE on it, while the engine still lists it.
 * A database of the project a dump dropped is made again, empty, so the engine lists no database that is gone, and the
 * import fails naming it.
 */
final class DroppedDatabases
{
    public function __construct(
        private readonly Mysql $mysql,
        private readonly User $user,
    ) {}

    /**
     * The databases the engine lists for the project that are on the server now.
     *
     * @return list<string>
     */
    public function present(): array
    {
        $listed = $this->listed();
        if ($listed === []) {
            return [];
        }
        $databases = $this->mysql->databases();

        return array_values(array_filter(
            $listed,
            static fn (string $name): bool => $databases->databaseExists($name),
        ));
    }

    /**
     * The databases the engine lists for the project, $also among them.
     *
     * @param  list<string>  $also
     * @return list<string>
     */
    public function listed(array $also = []): array
    {
        $rows = $this->user->mysqlDatabases->map(static fn (MysqlDatabase $row): string => (string) $row->database)->all();

        return array_values(array_unique([...$also, ...$rows]));
    }

    /**
     * @param  list<string>  $names  databases that were there before the import
     *
     * @throws RuntimeException naming the databases the dump dropped
     */
    public function makeAgain(array $names): void
    {
        if ($names === []) {
            return;
        }
        $databases = $this->mysql->databases();
        $dropped = array_values(array_filter($names, static fn (string $name): bool => ! $databases->databaseExists($name)));
        if ($dropped === []) {
            return;
        }

        $notMade = [];
        foreach ($dropped as $name) {
            try {
                $databases->createDatabase($name);
            } catch (\Throwable) {
                $notMade[] = $name;
            }
        }

        throw new RuntimeException(sprintf(
            'database import failed: the dump dropped %s (DROP DATABASE). %s Import a dump that does not drop its database.',
            implode(', ', $dropped),
            $notMade === []
                ? (count($dropped) === 1 ? 'It was created again, empty.' : 'They were created again, empty.')
                : 'Could not create again: '.implode(', ', $notMade).'.',
        ));
    }
}
