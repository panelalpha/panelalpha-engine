<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

use Symfony\Component\Process\Process;

/**
 * The recipes repository over git's smart HTTP, anonymously: `ls-remote` for the branch head and a one-commit clone
 * for the files. Neither counts against GitHub's API rate limit, which engines behind one address share.
 */
final class GitRecipeFetcher implements RecipeFetcher
{
    private const HEAD_TIMEOUT = 60;

    private const POLL_MICROSECONDS = 250_000;

    /**
     * @param  int  $timeout  seconds the clone may take
     * @param  int  $maxBytes  the most the clone may write, its history included
     * @param  list<string>  $protocols  the transports git may use
     */
    public function __construct(
        private readonly int $timeout = 300,
        private readonly int $maxBytes = 256 * 1024 * 1024,
        private readonly array $protocols = ['https', 'http'],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            max(10, (int) config('deploy.recipes.timeout', 300)),
            max(1024 * 1024, (int) config('deploy.recipes.max_bytes', 256 * 1024 * 1024)),
        );
    }

    public function head(string $url, string $branch): string
    {
        $process = $this->git(['ls-remote', '--heads', '--', $url, 'refs/heads/'.$branch], self::HEAD_TIMEOUT);
        try {
            $process->run();
        } catch (\Throwable $e) {
            throw new RecipeFetchFailed('git ls-remote did not finish: '.$e->getMessage(), 0, $e);
        }
        if (! $process->isSuccessful()) {
            throw new RecipeFetchFailed('git ls-remote failed: '.self::reason($process));
        }
        foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
            if (preg_match('#^([0-9a-f]{40}|[0-9a-f]{64})\s+refs/heads/(\S+)$#', $line, $m) === 1 && $m[2] === $branch) {
                return $m[1];
            }
        }

        throw new RecipeFetchFailed("The repository has no branch '{$branch}'.");
    }

    public function fetch(string $url, string $branch, string $target): string
    {
        $process = $this->git([
            '-c', 'core.symlinks=true',
            '-c', 'transfer.fsckObjects=true',
            'clone', '--quiet', '--depth', '1', '--single-branch', '--no-tags', '--template=',
            '--branch', $branch, '--', $url, $target,
        ], $this->timeout);
        $this->runCapped($process, $target);

        $rev = $this->git(['-C', $target, 'rev-parse', 'HEAD'], 30);
        $rev->run();
        $commit = trim($rev->getOutput());
        if (! $rev->isSuccessful() || preg_match('/^([0-9a-f]{40}|[0-9a-f]{64})$/', $commit) !== 1) {
            throw new RecipeFetchFailed('The clone has no commit checked out.');
        }
        RecipeStore::removeTree($target.'/.git');

        return $commit;
    }

    /** Runs the clone, stopping it once it has written more than the cap or run past the timeout. */
    private function runCapped(Process $process, string $target): void
    {
        try {
            $process->start();
            while ($process->isRunning()) {
                usleep(self::POLL_MICROSECONDS);
                $process->checkTimeout();
                if (self::treeSize($target) > $this->maxBytes) {
                    $process->stop(1);
                    throw new RecipeFetchFailed('The download was larger than '.intdiv($this->maxBytes, 1024 * 1024).' MB.');
                }
            }
        } catch (RecipeFetchFailed $e) {
            throw $e;
        } catch (\Throwable $e) {
            $process->stop(1);
            throw new RecipeFetchFailed('git clone did not finish: '.$e->getMessage(), 0, $e);
        }
        if (! $process->isSuccessful()) {
            throw new RecipeFetchFailed('git clone failed: '.self::reason($process));
        }
        if (self::treeSize($target) > $this->maxBytes) {
            throw new RecipeFetchFailed('The download was larger than '.intdiv($this->maxBytes, 1024 * 1024).' MB.');
        }
    }

    /** @param  list<string>  $args */
    private function git(array $args, int $timeout): Process
    {
        return new Process(
            ['git', '-c', 'credential.helper=', '-c', 'core.askpass=', ...$args],
            sys_get_temp_dir(),
            [
                'GIT_ALLOW_PROTOCOL' => implode(':', $this->protocols),
                'GIT_TERMINAL_PROMPT' => '0',
                'GIT_ASKPASS' => '/bin/false',
                'SSH_ASKPASS' => '/bin/false',
                'GIT_CONFIG_NOSYSTEM' => '1',
                'LC_ALL' => 'C',
                'LANG' => 'C',
            ],
            null,
            $timeout
        );
    }

    /** The bytes a tree holds, links counted as themselves. */
    public static function treeSize(string $dir): int
    {
        if (! is_dir($dir)) {
            return 0;
        }
        $total = 0;
        try {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                $stat = @lstat($file->getPathname());
                $total += $stat === false ? 0 : $stat['size'];
            }
        } catch (\UnexpectedValueException) {
            // A directory git is still writing can vanish between listing and reading; the next poll sees it.
        }

        return $total;
    }

    private static function reason(Process $process): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/', $process->getErrorOutput()) ?: []));

        return $lines === [] ? 'exit code '.$process->getExitCode() : mb_substr((string) end($lines), 0, 300);
    }
}
