<?php

namespace App\System\Project\Backup;

/** A kind of database a backup dumps and a restore loads back, each behind a dump of its own state. */
interface DumpedDatabases
{
    public function dump(string $name, string $dest): void;

    public function restore(string $name, string $sqlGzPath, ?int $timeout = null): void;

    public function exists(string $name): bool;

    public function create(string $name): void;

    public function drop(string $name): void;
}
