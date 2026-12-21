<?php

namespace App\Lib\Deploy\Telemetry;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Source\GitUrl;

/**
 * What the checkout on disk, not the account record, says about its repository: only facts that change a build.
 * {@see DeployReport::repo()} decides what is sent; a fact that cannot be read is absent, never an exception.
 */
final class CheckoutFacts
{
    /** Longest branch name kept. Longer than any branch anybody types. */
    public const MAX_BRANCH_BYTES = 120;

    /** `rev-parse --is-inside-work-tree` */
    public const IS_WORK_TREE = 'isWorkTree';

    /** `config --get remote.origin.url` */
    public const REMOTE_URL = 'remoteUrl';

    /** `log -1 --format=%H %ct` */
    public const HEAD_COMMIT = 'headCommit';

    /** `rev-parse --abbrev-ref HEAD` */
    public const BRANCH = 'branch';

    /** `rev-parse --is-shallow-repository` */
    public const IS_SHALLOW = 'isShallow';

    /** What `rev-parse --abbrev-ref HEAD` prints when nothing is checked out. */
    private const DETACHED = 'HEAD';

    /** The settings a read could use to start a program, off for every read. */
    private const OVERRIDES = ['-c', 'core.fsmonitor=false', '-c', 'log.showSignature=false'];

    private const WORDS = [
        self::IS_WORK_TREE => ['rev-parse', '--is-inside-work-tree'],
        self::REMOTE_URL => ['config', '--get', 'remote.origin.url'],
        self::HEAD_COMMIT => ['log', '-1', '--format=%H %ct'],
        self::BRANCH => ['rev-parse', '--abbrev-ref', 'HEAD'],
        self::IS_SHALLOW => ['rev-parse', '--is-shallow-repository'],
    ];

    /**
     * The git argv of one read in $dir.
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException for a name that is no read
     */
    public static function command(string $read, string $dir): array
    {
        $words = self::WORDS[$read] ?? throw new \InvalidArgumentException('Not a checkout read: '.$read);

        return ['git', '-c', 'safe.directory='.$dir, ...self::OVERRIDES, '-C', $dir, ...$words];
    }

    /**
     * Read one checkout.
     *
     * @param  callable(string, string): ?string  $run  runs one of the reads above in a directory and returns its stdout,
     *                                                  or null when it failed
     * @return array{
     *   present: bool,
     *   remote?: ?string,
     *   branch?: ?string,
     *   detached?: bool,
     *   commit?: ?string,
     *   committed_at?: ?int,
     *   shallow?: bool,
     *   submodules?: bool,
     *   lfs?: bool
     * }
     */
    public static function read(string $dir, callable $run): array
    {
        $dir = rtrim(trim($dir), '/');
        if ($dir === '') {
            return ['present' => false];
        }

        $git = self::gitIn($dir, $run);

        if ($git(self::IS_WORK_TREE) !== 'true') {
            return ['present' => false];
        }

        [$commit, $committedAt] = self::head($git);
        $branch = self::branch($git);

        return [
            'present' => true,
            'remote' => self::remote($git),
            'branch' => $branch,
            'detached' => $branch === null && $commit !== null,
            'commit' => $commit,
            'committed_at' => $committedAt,
            'shallow' => $git(self::IS_SHALLOW) === 'true',
            'submodules' => self::isFile($dir.'/.gitmodules'),
            'lfs' => self::usesLfs($dir.'/.gitattributes'),
        ];
    }

    /**
     * @param  callable(string, string): ?string  $run
     * @return \Closure(string): ?string
     */
    private static function gitIn(string $dir, callable $run): \Closure
    {
        return static function (string $read) use ($run, $dir): ?string {
            $out = $run($read, $dir);

            return is_string($out) ? trim($out) : null;
        };
    }

    /**
     * The remote, with any embedded credential stripped: an uploaded repository may have
     * `https://user:token@host/...` written into it, and that string must not survive being read.
     *
     * @param  callable(string): ?string  $git
     */
    private static function remote(callable $git): ?string
    {
        $url = $git(self::REMOTE_URL);
        if ($url === null || $url === '') {
            return null;
        }

        return GitUrl::sanitize($url);
    }

    /**
     * HEAD's commit and the second it was committed, in one call: an unborn HEAD (a `git init` nothing
     * was committed into) fails the whole command rather than half of it.
     *
     * @param  callable(string): ?string  $git
     * @return array{0: ?string, 1: ?int}
     */
    private static function head(callable $git): array
    {
        $line = $git(self::HEAD_COMMIT);
        if ($line === null || preg_match('/^([0-9a-f]{40}) (\d+)$/', $line, $m) !== 1) {
            return [null, null];
        }

        return [$m[1], (int) $m[2]];
    }

    /**
     * The checked-out branch, or null when HEAD is detached, as a deploy of a tag or a commit is; `detached`
     * tells that normal case apart from a branch nobody could read.
     *
     * @param  callable(string): ?string  $git
     */
    private static function branch(callable $git): ?string
    {
        $branch = $git(self::BRANCH);
        if ($branch === null || $branch === '' || $branch === self::DETACHED) {
            return null;
        }

        return strlen($branch) > self::MAX_BRANCH_BYTES
            ? substr($branch, 0, self::MAX_BRANCH_BYTES)
            : $branch;
    }

    /**
     * Whether the tree resolves anything through git-lfs, read from `.gitattributes`: the answer matters when lfs
     * is not installed, and a clone of 130-byte pointer stubs serves broken assets nothing else explains.
     */
    private static function usesLfs(string $path): bool
    {
        if (! self::isFile($path)) {
            return false;
        }

        $contents = AccountHomeRead::contents($path, 64 * 1024);

        return is_string($contents) && str_contains($contents, 'filter=lfs');
    }

    private static function isFile(string $path): bool
    {
        return @is_file($path);
    }
}
