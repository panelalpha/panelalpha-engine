<?php

namespace App\Lib\Deploy\Platform\RecipeSource;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The recipes repository over git's smart HTTP, anonymously: `ls-remote` for the branch head and a one-commit clone
 * for the files. Neither counts against GitHub's API rate limit, which engines behind one address share.
 */
final class GitRecipeFetcher implements RecipeFetcher
{
    /** An answer to `ls-remote` takes a second or two; a source that drops packets is given up on well before a minute. */
    private const HEAD_TIMEOUT = 15;

    /** A transfer moving under 1 KB/s for this long has stalled; git gives up instead of waiting for the whole timeout. */
    private const STALL_SECONDS = 20;

    private const POLL_MICROSECONDS = 250_000;

    /**
     * Seconds coreutils `timeout` waits after its TERM before it KILLs. It signals git's whole process group: stopping
     * git alone leaves git-remote-http stuck in connect() holding the pipes, and the run then waits out the kernel's
     * ~130 s connect timeout however short ours is.
     */
    private const KILL_GRACE = 2;

    /** `timeout`'s exit codes: 124 after its TERM, 137 when the KILL was needed. */
    private const TIMED_OUT = [124, 137];

    /**
     * @param  int  $timeout  seconds the clone may take
     * @param  int  $maxBytes  the most the clone may write, its history included
     * @param  list<string>  $protocols  the transports git may use
     * @param  int  $headTimeout  seconds the `ls-remote` may take
     * @param  string  $gitBinary  the git to run
     */
    public function __construct(
        private readonly int $timeout = 300,
        private readonly int $maxBytes = 256 * 1024 * 1024,
        private readonly array $protocols = ['https', 'http'],
        private readonly int $headTimeout = self::HEAD_TIMEOUT,
        private readonly string $gitBinary = 'git',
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
        $process = $this->git(['ls-remote', '--heads', '--', $url, 'refs/heads/'.$branch], $this->headTimeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new RecipeFetchFailed('Could not check '.$url.': '.self::host($url)." did not answer within {$this->headTimeout} s.", 0, $e);
        } catch (\Throwable $e) {
            throw new RecipeFetchFailed('Could not check '.$url.': git did not run ('.$e->getMessage().').', 0, $e);
        }
        if (in_array($process->getExitCode(), self::TIMED_OUT, true)) {
            throw new RecipeFetchFailed('Could not check '.$url.': '.self::host($url)." did not answer within {$this->headTimeout} s.");
        }
        if (! $process->isSuccessful()) {
            throw new RecipeFetchFailed('Could not check '.$url.': '.self::explain($process->getErrorOutput(), $url, $process->getExitCode()));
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
        $this->runCapped($process, $target, $url);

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
    private function runCapped(Process $process, string $target, string $url): void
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
        } catch (ProcessTimedOutException $e) {
            $process->stop(1);
            throw new RecipeFetchFailed("The download did not finish within {$this->timeout} s.", 0, $e);
        } catch (\Throwable $e) {
            $process->stop(1);
            throw new RecipeFetchFailed('The download did not run ('.$e->getMessage().').', 0, $e);
        }
        if (in_array($process->getExitCode(), self::TIMED_OUT, true)) {
            throw new RecipeFetchFailed("The download did not finish within {$this->timeout} s.");
        }
        if (! $process->isSuccessful()) {
            throw new RecipeFetchFailed('The download failed: '.self::explain($process->getErrorOutput(), $url, $process->getExitCode()));
        }
        if (self::treeSize($target) > $this->maxBytes) {
            throw new RecipeFetchFailed('The download was larger than '.intdiv($this->maxBytes, 1024 * 1024).' MB.');
        }
    }

    /** @param  list<string>  $args */
    private function git(array $args, int $timeout): Process
    {
        return new Process(
            ['timeout', '--kill-after='.self::KILL_GRACE, (string) $timeout, $this->gitBinary, '-c', 'credential.helper=', '-c', 'core.askpass=', '-c', 'http.lowSpeedLimit=1000', '-c', 'http.lowSpeedTime='.self::STALL_SECONDS, ...$args],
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
            // Only a backstop: `timeout` ends git first.
            $timeout + self::KILL_GRACE + 5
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

    /**
     * What git's stderr says went wrong, in one sentence an operator can act on: the host, whether it answered, and
     * whether the repository is there. Anything else is git's own last line, without its `fatal:` prefix.
     */
    public static function explain(string $stderr, string $url, ?int $exitCode = null): string
    {
        $host = self::host($url);
        $rules = [
            '~too slow|low speed~i' => "the transfer from {$host} stalled.",
            '~Could not resolve host~i' => "{$host} could not be resolved (no DNS answer).",
            '~(Connection|Operation) timed out|timed out after~i' => "{$host} did not answer in time.",
            '~Failed to connect|Couldn\'t connect|Could not connect|Connection refused|No route to host|Network is unreachable~i' => "{$host} is unreachable (the connection was refused or dropped).",
            '~SSL|certificate~i' => "the TLS connection to {$host} failed (certificate or handshake).",
            '~not found|returned error: 40[34]|could not read Username|Authentication failed|does not appear to be a git repository~i' => 'the repository was not found, or it is private.',
        ];
        foreach ($rules as $pattern => $sentence) {
            if (preg_match($pattern, $stderr) === 1) {
                return $sentence;
            }
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $stderr) ?: [])));
        if ($lines === []) {
            return 'git exited with code '.($exitCode ?? '?').'.';
        }
        $last = (string) preg_replace('/^(fatal|error):\s*/i', '', (string) end($lines));

        return rtrim(mb_substr($last, 0, 200), '.').'.';
    }

    /** The host part of a source URL, for messages; the URL itself when it has none (a file:// one in tests). */
    private static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : $url;
    }
}
