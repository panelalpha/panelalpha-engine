<?php

namespace App\System\Project\Git;

/**
 * Every git command a work tree runs in its checkout.
 */
final class Commands
{
    /** HEAD before a pull or push, kept for a person to go back to; the restore uses the commit it read itself. */
    public const string BACKUP_REF = 'refs/panelalpha/backup';

    /** Set in .git/config while connect() fetches, so other calls can say "wait" rather than "not connected". */
    public const string CONNECTING_KEY = 'panelalpha.connecting';

    private const string SYNC_MESSAGE = 'Sync from PanelAlpha';

    private const string LOG_FORMAT = '--format=%H%x1f%h%x1f%s%x1f%an%x1f%aI';

    private const string REF_FORMAT = '--format=%(refname)%1f%(refname:short)%1f%(upstream:short)%1f%(HEAD)';

    private const array NO_SUBMODULES = ['-c', 'fetch.recurseSubmodules=false'];

    public function __construct(private readonly string $checkout) {}

    public function isInsideWorkTree(): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--is-inside-work-tree']);
    }

    public function headCommit(): GitCommand
    {
        return $this->inCheckout(['rev-parse', 'HEAD']);
    }

    public function verifyHead(): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--verify', 'HEAD']);
    }

    public function isShallow(): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--is-shallow-repository']);
    }

    public function upstream(): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--abbrev-ref', '@{upstream}']);
    }

    public function verifyCommit(string $ref): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--verify', '--quiet', '--end-of-options', $ref.'^{commit}']);
    }

    public function verifyRemoteBranch(string $branch): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--verify', '--end-of-options', 'origin/'.$branch]);
    }

    public function status(): GitCommand
    {
        return $this->inCheckout(['status', '--porcelain']);
    }

    public function configValue(string $key): GitCommand
    {
        return $this->inCheckout(['config', '--get', $key]);
    }

    public function originFetchSpecs(): GitCommand
    {
        return $this->inCheckout(['config', '--get-all', 'remote.origin.fetch']);
    }

    public function markConnecting(int $since): GitCommand
    {
        return $this->inCheckout(['config', self::CONNECTING_KEY, (string) $since]);
    }

    public function clearConnecting(): GitCommand
    {
        return $this->inCheckout(['config', '--unset', self::CONNECTING_KEY]);
    }

    public function setBranchRemote(string $branch): GitCommand
    {
        return $this->inCheckout(['config', 'branch.'.$branch.'.remote', 'origin']);
    }

    public function setBranchMerge(string $branch): GitCommand
    {
        return $this->inCheckout(['config', 'branch.'.$branch.'.merge', 'refs/heads/'.$branch]);
    }

    public function removeOrigin(): GitCommand
    {
        return $this->inCheckout(['remote', 'remove', 'origin']);
    }

    public function addOrigin(string $url): GitCommand
    {
        return $this->inCheckout(['remote', 'add', 'origin', $url]);
    }

    public function setOriginUrl(string $url): GitCommand
    {
        return $this->inCheckout(['remote', 'set-url', 'origin', $url]);
    }

    public function addOriginBranch(string $branch): GitCommand
    {
        return $this->inCheckout(['remote', 'set-branches', '--add', 'origin', $branch]);
    }

    public function currentBranch(): GitCommand
    {
        return $this->inCheckout(['branch', '--show-current']);
    }

    public function setUpstream(string $branch): GitCommand
    {
        return $this->inCheckout(['branch', '--set-upstream-to=origin/'.$branch, $branch]);
    }

    public function pointHeadAt(string $branch): GitCommand
    {
        return $this->inCheckout(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch]);
    }

    public function init(): GitCommand
    {
        return $this->inCheckout(['init']);
    }

    /** Local and origin refs, one `for-each-ref` line each. */
    public function branchRefs(): GitCommand
    {
        return $this->inCheckout(['for-each-ref', self::REF_FORMAT, 'refs/heads/', 'refs/remotes/origin/']);
    }

    /** The revision goes in as a revision range, not a pathspec, so no `--` before it. */
    public function log(int $limit, ?string $revision): GitCommand
    {
        return $this->inCheckout([
            'log', '-n', (string) $limit, self::LOG_FORMAT, ...($revision !== null && $revision !== '' ? [$revision] : []),
        ]);
    }

    public function countAhead(): GitCommand
    {
        return $this->inCheckout(['rev-list', '--count', '@{upstream}..HEAD']);
    }

    public function countBehind(): GitCommand
    {
        return $this->inCheckout(['rev-list', '--count', 'HEAD..@{upstream}']);
    }

    public function resetHard(string $ref): GitCommand
    {
        return $this->inCheckout(['reset', '--hard', $ref]);
    }

    public function resetKeep(string $commit): GitCommand
    {
        return $this->inCheckout(['reset', '--keep', $commit]);
    }

    public function resetQuiet(string $commit): GitCommand
    {
        return $this->inCheckout(['reset', '--quiet', $commit]);
    }

    /** @param  list<string>  $paths  checkout-relative */
    public function unstage(array $paths): GitCommand
    {
        return $this->inCheckout(['--literal-pathspecs', 'reset', '--quiet', '--', ...$paths]);
    }

    public function clean(): GitCommand
    {
        return $this->inCheckout(['clean', '-fd']);
    }

    public function switchBranch(string $branch): GitCommand
    {
        return $this->inCheckout(['checkout', '-B', $branch, 'origin/'.$branch]);
    }

    public function writeTree(): GitCommand
    {
        return $this->inCheckout(['write-tree']);
    }

    public function keepBackup(string $commit): GitCommand
    {
        return $this->inCheckout(['update-ref', self::BACKUP_REF, $commit]);
    }

    public function deleteHead(): GitCommand
    {
        return $this->inCheckout(['update-ref', '-d', 'HEAD']);
    }

    public function readTree(string $tree): GitCommand
    {
        return $this->inCheckout(['read-tree', $tree]);
    }

    /** The identity goes along as on commit(): a merge that is not a fast-forward writes a commit too. */
    public function merge(string $branch, string $name, string $email): GitCommand
    {
        return $this->inCheckout(['-c', 'user.name='.$name, '-c', 'user.email='.$email, 'merge', 'origin/'.$branch]);
    }

    public function mergeFastForward(string $branch): GitCommand
    {
        return $this->inCheckout(['merge', '--ff-only', 'origin/'.$branch]);
    }

    public function abortMerge(): GitCommand
    {
        return $this->inCheckout(['merge', '--abort']);
    }

    public function headIsAncestorOf(string $branch): GitCommand
    {
        return $this->inCheckout(['merge-base', '--is-ancestor', 'HEAD', 'origin/'.$branch]);
    }

    public function unmergedPaths(): GitCommand
    {
        return $this->inCheckout(['diff', '--name-only', '--diff-filter=U']);
    }

    public function stagedPaths(): GitCommand
    {
        return $this->inCheckout(['-c', 'core.quotepath=off', 'diff', '--cached', '--name-only']);
    }

    /** Tracked paths modified against HEAD, staged or not. */
    public function changedPaths(): GitCommand
    {
        return $this->inCheckout(['diff', '--name-only', '--no-renames', '-z', 'HEAD']);
    }

    /** The paths origin's $branch changes against HEAD. */
    public function incomingPaths(string $branch): GitCommand
    {
        return $this->inCheckout(['diff', '--name-only', '--no-renames', '-z', 'HEAD', 'origin/'.$branch]);
    }

    public function treePaths(string $branch): GitCommand
    {
        return $this->inCheckout(['ls-tree', '-r', '--name-only', '-z', 'origin/'.$branch]);
    }

    public function indexPaths(): GitCommand
    {
        return $this->inCheckout(['ls-files', '-z']);
    }

    public function untrackedPaths(): GitCommand
    {
        return $this->inCheckout(['ls-files', '--others', '--exclude-standard', '-z']);
    }

    /** @param  list<string>  $paths  checkout-relative */
    public function trackedAmong(array $paths): GitCommand
    {
        return $this->inCheckout(['-c', 'core.quotepath=off', '--literal-pathspecs', 'ls-files', '--', ...$paths]);
    }

    public function addAll(): GitCommand
    {
        return $this->inCheckout(['add', '-A']);
    }

    /** Commits what is staged with the engine's own message. */
    public function commit(string $name, string $email): GitCommand
    {
        return $this->inCheckout(['-c', 'user.name='.$name, '-c', 'user.email='.$email, 'commit', '-m', self::SYNC_MESSAGE]);
    }

    public function push(string $branch): GitCommand
    {
        return $this->inCheckout(['push', 'origin', 'HEAD:'.$branch]);
    }

    public function originHeads(): GitCommand
    {
        return $this->inCheckout(['ls-remote', '--heads', 'origin']);
    }

    public function originHead(string $branch): GitCommand
    {
        return $this->inCheckout(['ls-remote', '--heads', 'origin', 'refs/heads/'.$branch]);
    }

    public function fetchTags(): GitCommand
    {
        return $this->inCheckout([...self::NO_SUBMODULES, 'fetch', '--tags', 'origin']);
    }

    public function fetchUnshallow(): GitCommand
    {
        return $this->inCheckout([...self::NO_SUBMODULES, 'fetch', '--unshallow', '--tags', 'origin']);
    }

    public function fetchShallow(string $ref): GitCommand
    {
        return $this->inCheckout([...self::NO_SUBMODULES, 'fetch', '--depth=1', 'origin', $ref]);
    }

    /** Origin's $branch, $commits deeper; no submodules. */
    public function deepen(int $commits, string $branch): GitCommand
    {
        return $this->inCheckout([
            ...self::NO_SUBMODULES, 'fetch', '--deepen='.$commits, 'origin', self::trackingRefspec($branch),
        ]);
    }

    public function fetchOrigin(): GitCommand
    {
        return $this->inCheckout([...self::NO_SUBMODULES, 'fetch', 'origin']);
    }

    public function fetchBranch(string $branch): GitCommand
    {
        return $this->inCheckout([...self::NO_SUBMODULES, 'fetch', 'origin', self::trackingRefspec($branch)]);
    }

    /** `ls-remote --heads` of $url outside any checkout, which a first connect has not made yet. */
    public static function headsAt(string $url): GitCommand
    {
        return GitCommand::of(['ls-remote', '--heads', $url]);
    }

    /** No -C: clone creates the directory. */
    public static function clone(string $url, ?string $branch, string $target): GitCommand
    {
        return GitCommand::of([
            '-c', 'safe.directory='.$target, 'clone', '--depth=1',
            ...($branch !== null && $branch !== '' ? ['--branch', $branch] : []),
            $url, $target,
        ]);
    }

    /**
     * @param  list<string>  $urlRewrites  `-c url.….insteadOf=…` pairs
     * @param  ?list<string>  $paths
     */
    public function submoduleUpdate(array $urlRewrites, bool $force, ?array $paths): GitCommand
    {
        return GitCommand::of([
            '-c', 'safe.directory='.$this->checkout,
            ...$urlRewrites,
            '-C', $this->checkout,
            'submodule', 'update', '--init', '--recursive', '--depth=1',
            ...($force ? ['--force'] : []),
            ...($paths === null ? [] : ['--', ...$paths]),
        ]);
    }

    /**
     * Untracked paths the ignore rules let through, local exclude included, a directory git tracks nothing in
     * as one `dir/` entry rather than every file under it.
     */
    public function untrackedEntries(): GitCommand
    {
        return $this->inCheckout(['ls-files', '--others', '--exclude-standard', '--directory', '--no-empty-directory', '-z']);
    }

    public function localExclude(): GitCommand
    {
        return $this->inCheckout(['rev-parse', '--show-prefix', '--git-path', 'info/exclude']);
    }

    public function differsFromHead(string $path): GitCommand
    {
        return $this->inCheckout(['diff', '--name-only', 'HEAD', '--', $path]);
    }

    public function restoreFromHead(string $path): GitCommand
    {
        return $this->inCheckout(['checkout', 'HEAD', '--', $path]);
    }

    public function showAtHead(string $path): GitCommand
    {
        return $this->inCheckout(['show', 'HEAD:'.$path]);
    }

    /** Every `.path` and `.url` key of `.gitmodules` in the work tree, which is what `submodule update --init` reads. */
    public function submoduleUrls(): GitCommand
    {
        return $this->inCheckout(['config', '--file', '.gitmodules', '-z', '--get-regexp', '\\.(path|url)$']);
    }

    public function submodulePathsAt(string $revision): GitCommand
    {
        return $this->inCheckout(['config', '--blob', $revision.':.gitmodules', '-z', '--get-regexp', '^submodule\..*\.path$']);
    }

    /** @param  list<string>  $paths */
    public function filesWithSubmodules(array $paths): GitCommand
    {
        return $this->inCheckout(['--literal-pathspecs', 'ls-files', '--recurse-submodules', '-z', '--', ...$paths]);
    }

    private static function trackingRefspec(string $branch): string
    {
        return '+refs/heads/'.$branch.':refs/remotes/origin/'.$branch;
    }

    /** @param  list<string>  $args */
    private function inCheckout(array $args): GitCommand
    {
        return GitCommand::of(['-c', 'safe.directory='.$this->checkout, '-C', $this->checkout, ...$args]);
    }
}
