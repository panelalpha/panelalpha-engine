<?php

namespace Tests\Integration\System\Webserver;

use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\System;
use App\System\Filesystem;
use App\System\Services\Webserver;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;

/**
 * A host for the webserver drivers: files live in memory, every command and write is journaled in order, and
 * `test -e`, the broker's one-file listing, its recursive file listing, `rm -f` and `mv` work on those files. Directory
 * listings come from memory only, so a driver that globs a directory itself (which www-data may not be able to read on a
 * host) finds nothing here either.
 */
final class WebserverHostDouble extends System
{
    private const ROOTS = 'PA_ROOT_LOCAL_ROOTS';

    /** @var array<string, string> */
    public array $files = [];

    /** @var list<string> */
    public array $journal = [];

    /** The webserver facade this host answers with, when a test needs its own; else the real one. */
    public ?Webserver $webserver = null;

    /** @var list<string> what `lswsctrl status` answers, one ask each; once they are used up, that litespeed runs */
    public array $litespeedStatuses = [];

    public function __construct(private string $templatesDir, private string $engineDir = '/opt/engine') {}

    public function webserver(): Webserver
    {
        return $this->webserver ?? parent::webserver();
    }

    public function engineDirPath(): string
    {
        return $this->engineDir;
    }

    public function templatesDirPath(): string
    {
        return $this->templatesDir;
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $this->journal[] = 'exec '.self::line($cmd);

        return '';
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $this->journal[] = 'run '.self::line($cmd);
        if (is_array($cmd) && end($cmd) === 'status'
            && in_array(LocalRoot::action(array_values($cmd)), ['compose.litespeedControl', 'compose.phpServerLitespeedControl'], true)) {
            return FakeProcess::ok(array_shift($this->litespeedStatuses) ?? "litespeed is running with PID 41.\n");
        }
        if (is_array($cmd) && LocalRoot::action(array_values($cmd)) === 'account.readInHome') {
            $path = LocalRoot::values(array_values($cmd))[1];

            return isset($this->files[$path]) ? FakeProcess::ok($this->files[$path]) : FakeProcess::failed();
        }
        $argv = is_array($cmd) ? $this->plain($cmd) : [];
        if (array_slice($argv, 0, 2) === ['test', '-e']) {
            return isset($this->files[$argv[2]]) ? FakeProcess::ok() : FakeProcess::failed();
        }
        if (array_slice($argv, 0, 3) === ['ls', '-1', '--']) {
            return isset($this->files[$argv[3]]) ? FakeProcess::ok() : FakeProcess::failed();
        }
        if (array_slice($argv, 0, 3) === ['ls', '-1A', '--']) {
            $names = [];
            foreach (array_keys($this->files) as $file) {
                if (dirname((string) $file) === $argv[3]) {
                    $names[] = basename((string) $file);
                }
            }
            if ($names === []) {
                return FakeProcess::failed();
            }
            sort($names);

            return FakeProcess::ok(implode("\n", $names));
        }
        if (array_slice($argv, 0, 2) === ['mv', '--']) {
            $this->move($argv[2], $argv[3]);
        }
        if (($argv[0] ?? null) === 'find' && array_slice($argv, 2) === ['-type', 'f', '-printf', '%P\\n']) {
            return FakeProcess::ok($this->relativeFilePaths($argv[1]));
        }
        if (array_slice($argv, 0, 3) === ['rm', '-f', '--']) {
            foreach (array_slice($argv, 3) as $path) {
                unset($this->files[$path]);
            }
        }

        return FakeProcess::ok();
    }

    public function runProcessWithCallbacks(
        string|array $cmd,
        array $env = [],
        int $timeout = 600,
        ?callable $onStart = null,
        ?callable $onOutput = null,
        ?StepWatchdog $watchdog = null
    ): Process {
        return $this->runProcess($cmd, $env, $timeout);
    }

    /** What the broker's `find -printf %P` prints for the in-memory files under $dir: no root, no real directory. */
    private function relativeFilePaths(string $dir): string
    {
        $prefix = rtrim($dir, '/').'/';
        $paths = [];
        foreach (array_keys($this->files) as $file) {
            if (str_starts_with($file, $prefix)) {
                $paths[] = substr($file, strlen($prefix))."\n";
            }
        }

        return implode('', $paths);
    }

    private function move(string $from, string $to): void
    {
        if (array_key_exists($from, $this->files)) {
            $this->files[$to] = $this->files[$from];
            unset($this->files[$from]);
        }
    }

    public function filesystem(): Filesystem
    {
        return new class($this) extends Filesystem
        {
            public function __construct(private WebserverHostDouble $host)
            {
                parent::__construct($host);
            }

            public function fileGetContents(string $path): string
            {
                if (array_key_exists($path, $this->host->files)) {
                    return $this->host->files[$path];
                }
                if (is_file($path)) {
                    return (string) file_get_contents($path);
                }

                throw new \RuntimeException("no such file: {$path}");
            }

            public function cat(string $path): ?string
            {
                try {
                    return $this->fileGetContents($path);
                } catch (\RuntimeException) {
                    return null;
                }
            }

            public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
            {
                $this->host->journal[] = "put {$path} ".($chown ?? '-')."\n{$contents}\n<<< end of {$path}";
                $this->host->files[$path] = $contents;
            }

            /** Journaled apart from a put: a file staged and renamed over $path, never rewritten in place. */
            public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
            {
                $this->host->journal[] = "replace {$path} ".($chown ?? '-')."\n{$contents}\n<<< end of {$path}";
                $this->host->files[$path] = $contents;
            }

            public function fileExists(string $path): bool
            {
                return array_key_exists($path, $this->host->files);
            }

            public function directoryExists(string $path): bool
            {
                foreach (array_keys($this->host->files) as $file) {
                    if (str_starts_with((string) $file, rtrim($path, '/').'/')) {
                        return true;
                    }
                }

                return false;
            }

            public function ls(string $path): array
            {
                $this->host->journal[] = "ls {$path}";
                $names = [];
                foreach (array_keys($this->host->files) as $file) {
                    if (dirname($file) === $path) {
                        $names[] = basename($file);
                    }
                }
                sort($names);

                return $names;
            }
        };
    }

    public function snapshot(): string
    {
        return implode("\n", $this->journal)."\n";
    }

    /** @param string|list<string> $cmd */
    private static function line(string|array $cmd): string
    {
        return is_array($cmd) ? (string) json_encode($cmd, JSON_UNESCAPED_SLASHES) : $cmd;
    }

    /**
     * The broker's plan with its engine root moved to this host's.
     *
     * @param  list<string>  $cmd
     * @return list<string>
     */
    private function plain(array $cmd): array
    {
        $before = getenv(self::ROOTS);
        putenv(self::ROOTS.'='.json_encode(['engine' => $this->engineDirPath()]));
        try {
            return LocalRoot::plain($cmd);
        } finally {
            putenv($before === false ? self::ROOTS : self::ROOTS.'='.$before);
        }
    }
}
