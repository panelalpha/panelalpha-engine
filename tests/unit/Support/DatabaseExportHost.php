<?php

namespace Tests\Support;

use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The engine host a database export talks to: it answers how much room the disk
 * has left and which directories exist, records every root request it is
 * handed, and lets the dump answer with bytes, a failure, or a look at the
 * account's lock. Staged files land in a temporary exchange directory of its own.
 */
class DatabaseExportHost extends RecordingSystem
{
    /** Runs while the dump is being written, before anything is installed. */
    public ?\Closure $duringDump = null;

    public bool $dumpFails = false;

    /** @var list<string> what `files.isDirectory` finds; the homes and the home only, unless a test adds `exports` */
    public array $directories;

    /** @var array<string, Process> answers by broker action, for the actions a test makes fail */
    public array $answers = [];

    public readonly string $exchange;

    private string|false $exchangeBefore;

    public function __construct(
        private readonly string $home = '/home/alice',
        private readonly int $freeBytes = 1024 * 1024 * 1024,
        private readonly int $databaseBytes = 1024,
        private readonly string $dumpContents = "-- Dump completed\n",
    ) {
        $this->directories = ['/', '/home', $home];
        $this->exchange = sys_get_temp_dir().'/pa-db-export-exchange-'.bin2hex(random_bytes(4));
        mkdir($this->exchange, 0777, true);
        $this->exchangeBefore = getenv('PA_EXCHANGE_DIR');
        putenv('PA_EXCHANGE_DIR='.$this->exchange);
    }

    /** Puts the exchange directory back and removes this host's. */
    public function discard(): void
    {
        putenv($this->exchangeBefore === false ? 'PA_EXCHANGE_DIR' : 'PA_EXCHANGE_DIR='.$this->exchangeBefore);
        foreach (glob($this->exchange.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->exchange);
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $action = is_array($cmd) ? LocalRoot::action($cmd) : null;
        if ($action === 'files.isDirectory') {
            $values = LocalRoot::values($cmd);

            return in_array(end($values), $this->directories, true) ? FakeProcess::ok() : FakeProcess::failed();
        }
        if ($action === 'files.deviceNumbers') {
            return FakeProcess::ok("2049\n2049\n");
        }

        $this->commands[] = $cmd;

        return $this->answers[$action ?? ''] ?? FakeProcess::ok();
    }

    public function projectHomeDirPath(string $username): string
    {
        return $this->home;
    }

    /** `df -P <path>` in the shape the free-space probe parses. */
    public function execOnHost(array $cmd, array $env = [], int $timeout = 600): string
    {
        return "Filesystem 1024-blocks Used Available Capacity Mounted on\n"
            .'/dev/sda1 2000000 1000 '.intdiv($this->freeBytes, 1024)." 1% /home\n";
    }

    public function mysql(): Mysql
    {
        return new class($this) extends Mysql
        {
            public function __construct(private readonly DatabaseExportHost $engineHost)
            {
                parent::__construct($engineHost);
            }

            public function databases(): Databases
            {
                return new class($this->engineHost) extends Databases
                {
                    public function __construct(private readonly DatabaseExportHost $engineHost)
                    {
                        parent::__construct(new PDO('sqlite::memory:'));
                    }

                    public function getDatabaseSize(string $name): int
                    {
                        return $this->engineHost->databaseBytes();
                    }
                };
            }

            public function dumpToGzip(string $name, string $dest, ?string $table = null): void
            {
                $this->engineHost->dump($name, $dest, $table);
            }
        };
    }

    public function databaseBytes(): int
    {
        return $this->databaseBytes;
    }

    public function dump(string $database, string $dest, ?string $table): void
    {
        if ($this->duringDump !== null) {
            ($this->duringDump)($database, $table);
        }

        if ($this->dumpFails) {
            @unlink($dest);
            throw new RuntimeException('mysqldump failed: boom');
        }

        file_put_contents($dest, $this->dumpContents);
    }

    /** The broker requests recorded for one action, in order, as the values they carried. */
    public function valuesOf(string $action): array
    {
        $found = [];
        foreach ($this->commands as $command) {
            if (is_array($command) && LocalRoot::action($command) === $action) {
                $found[] = LocalRoot::values($command);
            }
        }

        return $found;
    }

    /** @return list<string> the broker actions recorded, in order */
    public function actions(): array
    {
        return array_values(array_filter(array_map(
            static fn (array|string $command): ?string => is_array($command) ? LocalRoot::action($command) : null,
            $this->commands,
        )));
    }
}
