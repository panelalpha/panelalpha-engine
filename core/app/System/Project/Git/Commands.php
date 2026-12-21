<?php

namespace App\System\Project\Git;

use App\System\Privileged\AccountGit;
use App\System\Privileged\GitRemote;

/**
 * Every git command a work tree runs in its checkout, each with the broker action that runs it on the host.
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
        return $this->local(['rev-parse', '--is-inside-work-tree'], fn (AccountGit $git) => $git->isInsideWorkTree($this->checkout));
    }

    /** The checkout's git directory and the one it shares with other work trees, absolute and with links resolved. */
    public function repositoryDirs(): GitCommand
    {
        return $this->local(
            ['rev-parse', '--path-format=absolute', '--absolute-git-dir', '--git-common-dir'],
            fn (AccountGit $git) => $git->repositoryDirs($this->checkout),
        );
    }

    public function headCommit(): GitCommand
    {
        return $this->local(['rev-parse', 'HEAD'], fn (AccountGit $git) => $git->headCommit($this->checkout));
    }

    public function verifyHead(): GitCommand
    {
        return $this->local(['rev-parse', '--verify', 'HEAD'], fn (AccountGit $git) => $git->verifyHead($this->checkout));
    }

    public function isShallow(): GitCommand
    {
        return $this->local(['rev-parse', '--is-shallow-repository'], fn (AccountGit $git) => $git->isShallow($this->checkout));
    }

    public function upstream(): GitCommand
    {
        return $this->local(['rev-parse', '--abbrev-ref', '@{upstream}'], fn (AccountGit $git) => $git->upstream($this->checkout));
    }

    public function verifyCommit(string $ref): GitCommand
    {
        return $this->local(
            ['rev-parse', '--verify', '--quiet', '--end-of-options', $ref.'^{commit}'],
            fn (AccountGit $git) => $git->verifyCommit($this->checkout, $ref),
        );
    }

    public function verifyRemoteBranch(string $branch): GitCommand
    {
        return $this->local(
            ['rev-parse', '--verify', '--end-of-options', 'origin/'.$branch],
            fn (AccountGit $git) => $git->verifyRemoteBranch($this->checkout, $branch),
        );
    }

    public function status(): GitCommand
    {
        return $this->local(['status', '--porcelain'], fn (AccountGit $git) => $git->status($this->checkout));
    }

    public function configValue(string $key): GitCommand
    {
        return $this->local(['config', '--get', $key], fn (AccountGit $git) => $git->configValue($this->checkout, $key));
    }

    public function originFetchSpecs(): GitCommand
    {
        return $this->local(['config', '--get-all', 'remote.origin.fetch'], fn (AccountGit $git) => $git->originFetchSpecs($this->checkout));
    }

    public function markConnecting(int $since): GitCommand
    {
        return $this->local(['config', self::CONNECTING_KEY, (string) $since], fn (AccountGit $git) => $git->markConnecting($this->checkout, $since));
    }

    public function clearConnecting(): GitCommand
    {
        return $this->local(['config', '--unset', self::CONNECTING_KEY], fn (AccountGit $git) => $git->clearConnecting($this->checkout));
    }

    public function setBranchRemote(string $branch): GitCommand
    {
        return $this->local(
            ['config', 'branch.'.$branch.'.remote', 'origin'],
            fn (AccountGit $git) => $git->setBranchRemote($this->checkout, $branch),
        );
    }

    public function setBranchMerge(string $branch): GitCommand
    {
        return $this->local(
            ['config', 'branch.'.$branch.'.merge', 'refs/heads/'.$branch],
            fn (AccountGit $git) => $git->setBranchMerge($this->checkout, $branch),
        );
    }

    public function removeOrigin(): GitCommand
    {
        return $this->local(['remote', 'remove', 'origin'], fn (AccountGit $git) => $git->removeOrigin($this->checkout));
    }

    public function addOrigin(string $url): GitCommand
    {
        return $this->local(['remote', 'add', 'origin', $url], fn (AccountGit $git) => $git->addOrigin($this->checkout, $url));
    }

    public function setOriginUrl(string $url): GitCommand
    {
        return $this->local(['remote', 'set-url', 'origin', $url], fn (AccountGit $git) => $git->setOriginUrl($this->checkout, $url));
    }

    public function addOriginBranch(string $branch): GitCommand
    {
        return $this->local(
            ['remote', 'set-branches', '--add', 'origin', $branch],
            fn (AccountGit $git) => $git->addOriginBranch($this->checkout, $branch),
        );
    }

    public function originUrls(): GitCommand
    {
        return $this->local(['remote', 'get-url', '--all', 'origin'], fn (AccountGit $git) => $git->originUrls($this->checkout));
    }

    public function originPushUrls(): GitCommand
    {
        return $this->local(['remote', 'get-url', '--all', '--push', 'origin'], fn (AccountGit $git) => $git->originPushUrls($this->checkout));
    }

    public function currentBranch(): GitCommand
    {
        return $this->local(['branch', '--show-current'], fn (AccountGit $git) => $git->currentBranch($this->checkout));
    }

    public function setUpstream(string $branch): GitCommand
    {
        return $this->local(
            ['branch', '--set-upstream-to=origin/'.$branch, $branch],
            fn (AccountGit $git) => $git->setUpstream($this->checkout, $branch),
        );
    }

    public function pointHeadAt(string $branch): GitCommand
    {
        return $this->local(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch], fn (AccountGit $git) => $git->pointHeadAt($this->checkout, $branch));
    }

    public function init(): GitCommand
    {
        return $this->local(['init'], fn (AccountGit $git) => $git->init($this->checkout));
    }

    /** Local and origin refs, one `for-each-ref` line each. */
    public function branchRefs(): GitCommand
    {
        return $this->local(
            ['for-each-ref', self::REF_FORMAT, 'refs/heads/', 'refs/remotes/origin/'],
            fn (AccountGit $git) => $git->branchRefs($this->checkout),
        );
    }

    /** The revision goes in as a revision range, not a pathspec, so no `--` before it. */
    public function log(int $limit, ?string $revision): GitCommand
    {
        return $this->local(
            ['log', '-n', (string) $limit, self::LOG_FORMAT, ...($revision !== null && $revision !== '' ? [$revision] : [])],
            fn (AccountGit $git) => $git->log($this->checkout, $limit, $revision),
        );
    }

    public function countAhead(): GitCommand
    {
        return $this->local(['rev-list', '--count', '@{upstream}..HEAD'], fn (AccountGit $git) => $git->countAhead($this->checkout));
    }

    public function countBehind(): GitCommand
    {
        return $this->local(['rev-list', '--count', 'HEAD..@{upstream}'], fn (AccountGit $git) => $git->countBehind($this->checkout));
    }

    public function resetHard(string $ref): GitCommand
    {
        return $this->local(['reset', '--hard', $ref], fn (AccountGit $git) => $git->resetHard($this->checkout, $ref));
    }

    public function resetKeep(string $commit): GitCommand
    {
        return $this->local(['reset', '--keep', $commit], fn (AccountGit $git) => $git->resetKeep($this->checkout, $commit));
    }

    public function resetQuiet(string $commit): GitCommand
    {
        return $this->local(['reset', '--quiet', $commit], fn (AccountGit $git) => $git->resetQuiet($this->checkout, $commit));
    }

    /** @param  list<string>  $paths  checkout-relative */
    public function unstage(array $paths): GitCommand
    {
        return $this->local(
            ['--literal-pathspecs', 'reset', '--quiet', '--', ...$paths],
            fn (AccountGit $git) => $git->unstage($this->checkout, $paths),
        );
    }

    public function clean(): GitCommand
    {
        return $this->local(['clean', '-fd'], fn (AccountGit $git) => $git->clean($this->checkout));
    }

    public function switchBranch(string $branch): GitCommand
    {
        return $this->local(['checkout', '-B', $branch, 'origin/'.$branch], fn (AccountGit $git) => $git->switchBranch($this->checkout, $branch));
    }

    public function writeTree(): GitCommand
    {
        return $this->local(['write-tree'], fn (AccountGit $git) => $git->writeTree($this->checkout));
    }

    public function keepBackup(string $commit): GitCommand
    {
        return $this->local(['update-ref', self::BACKUP_REF, $commit], fn (AccountGit $git) => $git->keepBackup($this->checkout, $commit));
    }

    public function deleteHead(): GitCommand
    {
        return $this->local(['update-ref', '-d', 'HEAD'], fn (AccountGit $git) => $git->deleteHead($this->checkout));
    }

    public function readTree(string $tree): GitCommand
    {
        return $this->local(['read-tree', $tree], fn (AccountGit $git) => $git->readTree($this->checkout, $tree));
    }

    /** The identity goes along as on commit(): a merge that is not a fast-forward writes a commit too. */
    public function merge(string $branch, string $name, string $email): GitCommand
    {
        return $this->local(
            ['-c', 'user.name='.$name, '-c', 'user.email='.$email, 'merge', 'origin/'.$branch],
            fn (AccountGit $git) => $git->merge($this->checkout, $branch, $name, $email),
        );
    }

    public function mergeFastForward(string $branch): GitCommand
    {
        return $this->local(['merge', '--ff-only', 'origin/'.$branch], fn (AccountGit $git) => $git->mergeFastForward($this->checkout, $branch));
    }

    public function abortMerge(): GitCommand
    {
        return $this->local(['merge', '--abort'], fn (AccountGit $git) => $git->abortMerge($this->checkout));
    }

    public function headIsAncestorOf(string $branch): GitCommand
    {
        return $this->local(
            ['merge-base', '--is-ancestor', 'HEAD', 'origin/'.$branch],
            fn (AccountGit $git) => $git->headIsAncestorOf($this->checkout, $branch),
        );
    }

    public function unmergedPaths(): GitCommand
    {
        return $this->local(['diff', '--name-only', '--diff-filter=U'], fn (AccountGit $git) => $git->unmergedPaths($this->checkout));
    }

    public function stagedPaths(): GitCommand
    {
        return $this->local(
            ['-c', 'core.quotepath=off', 'diff', '--cached', '--name-only'],
            fn (AccountGit $git) => $git->stagedPaths($this->checkout),
        );
    }

    /** Tracked paths modified against HEAD, staged or not. */
    public function changedPaths(): GitCommand
    {
        return $this->local(['diff', '--name-only', '--no-renames', '-z', 'HEAD'], fn (AccountGit $git) => $git->changedPaths($this->checkout));
    }

    /** The paths origin's $branch changes against HEAD. */
    public function incomingPaths(string $branch): GitCommand
    {
        return $this->local(
            ['diff', '--name-only', '--no-renames', '-z', 'HEAD', 'origin/'.$branch],
            fn (AccountGit $git) => $git->incomingPaths($this->checkout, $branch),
        );
    }

    public function treePaths(string $branch): GitCommand
    {
        return $this->local(
            ['ls-tree', '-r', '--name-only', '-z', 'origin/'.$branch],
            fn (AccountGit $git) => $git->treePaths($this->checkout, $branch),
        );
    }

    public function indexPaths(): GitCommand
    {
        return $this->local(['ls-files', '-z'], fn (AccountGit $git) => $git->indexPaths($this->checkout));
    }

    public function untrackedPaths(): GitCommand
    {
        return $this->local(['ls-files', '--others', '--exclude-standard', '-z'], fn (AccountGit $git) => $git->untrackedPaths($this->checkout));
    }

    /** @param  list<string>  $paths  checkout-relative */
    public function trackedAmong(array $paths): GitCommand
    {
        return $this->local(
            ['-c', 'core.quotepath=off', '--literal-pathspecs', 'ls-files', '--', ...$paths],
            fn (AccountGit $git) => $git->trackedAmong($this->checkout, $paths),
        );
    }

    public function addAll(): GitCommand
    {
        return $this->local(['add', '-A'], fn (AccountGit $git) => $git->addAll($this->checkout));
    }

    /** Commits what is staged with the engine's own message. */
    public function commit(string $name, string $email): GitCommand
    {
        return $this->local(
            ['-c', 'user.name='.$name, '-c', 'user.email='.$email, 'commit', '-m', self::SYNC_MESSAGE],
            fn (AccountGit $git) => $git->commit($this->checkout, $name, $email),
        );
    }

    public function push(string $branch): GitCommand
    {
        return $this->remote(['push', 'origin', 'HEAD:'.$branch], fn (AccountGit $git, GitRemote $remote) => $git->push($this->checkout, $remote, $branch));
    }

    public function originHeads(): GitCommand
    {
        return $this->remote(['ls-remote', '--heads', 'origin'], fn (AccountGit $git, GitRemote $remote) => $git->originHeads($this->checkout, $remote));
    }

    public function originHead(string $branch): GitCommand
    {
        return $this->remote(
            ['ls-remote', '--heads', 'origin', 'refs/heads/'.$branch],
            fn (AccountGit $git, GitRemote $remote) => $git->originHead($this->checkout, $remote, $branch),
        );
    }

    public function fetchTags(): GitCommand
    {
        return $this->remote([...self::NO_SUBMODULES, 'fetch', '--tags', 'origin'], fn (AccountGit $git, GitRemote $remote) => $git->fetchTags($this->checkout, $remote));
    }

    public function fetchUnshallow(): GitCommand
    {
        return $this->remote(
            [...self::NO_SUBMODULES, 'fetch', '--unshallow', '--tags', 'origin'],
            fn (AccountGit $git, GitRemote $remote) => $git->fetchUnshallow($this->checkout, $remote),
        );
    }

    public function fetchShallow(string $ref): GitCommand
    {
        return $this->remote(
            [...self::NO_SUBMODULES, 'fetch', '--depth=1', 'origin', $ref],
            fn (AccountGit $git, GitRemote $remote) => $git->fetchShallow($this->checkout, $remote, $ref),
        );
    }

    /** Origin's $branch, $commits deeper; no submodules. */
    public function deepen(int $commits, string $branch): GitCommand
    {
        return $this->remote(
            [...self::NO_SUBMODULES, 'fetch', '--deepen='.$commits, 'origin', self::trackingRefspec($branch)],
            fn (AccountGit $git, GitRemote $remote) => $git->deepen($this->checkout, $remote, $commits, $branch),
        );
    }

    public function fetchOrigin(): GitCommand
    {
        return $this->remote(
            [...self::NO_SUBMODULES, 'fetch', 'origin'],
            fn (AccountGit $git, GitRemote $remote) => $git->fetchOrigin($this->checkout, $remote),
        );
    }

    public function fetchBranch(string $branch): GitCommand
    {
        return $this->remote(
            [...self::NO_SUBMODULES, 'fetch', 'origin', self::trackingRefspec($branch)],
            fn (AccountGit $git, GitRemote $remote) => $git->fetchBranch($this->checkout, $remote, $branch),
        );
    }

    /** `ls-remote --heads` of $url outside any checkout, which a first connect has not made yet. */
    public static function headsAt(string $url): GitCommand
    {
        return GitCommand::remote(['ls-remote', '--heads', $url], static fn (AccountGit $git, GitRemote $remote) => $git->headsAt($remote, $url));
    }

    /** No -C: clone creates the directory. */
    public static function clone(string $url, ?string $branch, string $target): GitCommand
    {
        return GitCommand::shellOnly([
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
        return GitCommand::shellOnly([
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
        return $this->shellOnly(['ls-files', '--others', '--exclude-standard', '--directory', '--no-empty-directory', '-z']);
    }

    public function localExclude(): GitCommand
    {
        return $this->shellOnly(['rev-parse', '--show-prefix', '--git-path', 'info/exclude']);
    }

    public function differsFromHead(string $path): GitCommand
    {
        return $this->shellOnly(['diff', '--name-only', 'HEAD', '--', $path]);
    }

    public function restoreFromHead(string $path): GitCommand
    {
        return $this->shellOnly(['checkout', 'HEAD', '--', $path]);
    }

    public function showAtHead(string $path): GitCommand
    {
        return $this->shellOnly(['show', 'HEAD:'.$path]);
    }

    /** Every `.path` and `.url` key of `.gitmodules` in the work tree, which is what `submodule update --init` reads. */
    public function submoduleUrls(): GitCommand
    {
        return $this->shellOnly(['config', '--file', '.gitmodules', '-z', '--get-regexp', '\\.(path|url)$']);
    }

    public function submodulePathsAt(string $revision): GitCommand
    {
        return $this->shellOnly(['config', '--blob', $revision.':.gitmodules', '-z', '--get-regexp', '^submodule\..*\.path$']);
    }

    /** @param  list<string>  $paths */
    public function filesWithSubmodules(array $paths): GitCommand
    {
        return $this->shellOnly(['--literal-pathspecs', 'ls-files', '--recurse-submodules', '-z', '--', ...$paths]);
    }

    private static function trackingRefspec(string $branch): string
    {
        return '+refs/heads/'.$branch.':refs/remotes/origin/'.$branch;
    }

    /** @return list<string> */
    private function inCheckout(): array
    {
        return ['-c', 'safe.directory='.$this->checkout, '-C', $this->checkout];
    }

    /**
     * @param  list<string>  $args
     * @param  \Closure(AccountGit): list<string>  $onHost
     */
    private function local(array $args, \Closure $onHost): GitCommand
    {
        return GitCommand::local([...$this->inCheckout(), ...$args], $onHost);
    }

    /**
     * @param  list<string>  $args
     * @param  \Closure(AccountGit, GitRemote): list<string>  $onHost
     */
    private function remote(array $args, \Closure $onHost): GitCommand
    {
        return GitCommand::remote([...$this->inCheckout(), ...$args], $onHost);
    }

    /** @param  list<string>  $args */
    private function shellOnly(array $args): GitCommand
    {
        return GitCommand::shellOnly([...$this->inCheckout(), ...$args]);
    }
}
