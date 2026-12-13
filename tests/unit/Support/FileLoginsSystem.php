<?php

namespace Tests\Support;

use App\Models\User;
use App\System\Filesystem;
use App\System\Services\Mysql;

/**
 * A host whose every account is uid and gid 1001 and every command succeeds, keeping the logins.conf it is given: what
 * the FTP and SFTP services are told about a project's file logins, without either service.
 */
class FileLoginsSystem extends RecordingSystem
{
    public ?string $loginsConf = null;

    public string $output = "1001\n";

    public function rebuildProjectDomains(User $user): bool
    {
        return true;
    }

    public function mysql(): Mysql
    {
        return new RecordingMysql();
    }

    public function filesystem(): Filesystem
    {
        return new class($this) extends Filesystem
        {
            public function __construct(private readonly FileLoginsSystem $host)
            {
                parent::__construct($host);
            }

            public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
            {
                if (str_ends_with($path, '/config/sftp/logins.conf')) {
                    $this->host->loginsConf = $contents;
                }
            }
        };
    }
}
