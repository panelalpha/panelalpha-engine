<?php

namespace App\System\Privileged;

use App\System\Project\Git\Ref;

/**
 * The broker's `account-git` actions: one git operation in a checkout on the host, run as the account in the host's
 * namespaces, so the checkout's hooks run as the tenant. The broker builds git's environment and the whole command.
 */
final class AccountGit
{
    private const string AREA = 'account-git';

    private const string OBJECT_NAME = '/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/';

    private const array CONFIG_KEYS = ['remote.origin.url', 'panelalpha.connecting', 'user.name', 'user.email'];

    private const string BRANCH_MERGE_KEY = '/\Abranch\.(.+)\.merge\z/s';

    private const string PIN = '/\A[^:\[\]]+:[0-9]+:(?:\[[0-9A-Fa-f:.]+\]|[0-9.]+)\z/';

    private readonly string $username;

    public function __construct(string $username)
    {
        $this->username = Arguments::username($username);
    }

    /** @return list<string> */
    public function isInsideWorkTree(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function repositoryDirs(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function headCommit(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function verifyHead(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function isShallow(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function upstream(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function verifyCommit(string $checkout, string $ref): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($ref)]);
    }

    /** @return list<string> */
    public function verifyRemoteBranch(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /**
     * `status --porcelain`.
     *
     * @return list<string>
     */
    public function status(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function configValue(string $checkout, string $key): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::configKey($key)]);
    }

    /** @return list<string> */
    public function originFetchSpecs(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function markConnecting(string $checkout, int $since): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [HostValues::count($since, 'connect start')]);
    }

    /** @return list<string> */
    public function clearConnecting(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function setBranchRemote(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function setBranchMerge(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function removeOrigin(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function addOrigin(string $checkout, string $url): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::remoteUrl($url)]);
    }

    /** @return list<string> */
    public function setOriginUrl(string $checkout, string $url): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::remoteUrl($url)]);
    }

    /** @return list<string> */
    public function addOriginBranch(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function originUrls(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function originPushUrls(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function currentBranch(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function setUpstream(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function pointHeadAt(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function init(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function branchRefs(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function log(string $checkout, int $limit, ?string $revision): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [
            HostValues::count($limit, 'commit count'),
            $revision === null || $revision === '' ? '' : self::ref($revision),
        ]);
    }

    /** @return list<string> */
    public function countAhead(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function countBehind(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function resetHard(string $checkout, string $ref): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($ref)]);
    }

    /** @return list<string> */
    public function resetKeep(string $checkout, string $commit): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::objectName($commit)]);
    }

    /** @return list<string> */
    public function resetQuiet(string $checkout, string $commit): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::objectName($commit)]);
    }

    /**
     * @param  array<int, string>  $paths  checkout-relative
     * @return list<string>
     */
    public function unstage(string $checkout, array $paths): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, self::checkoutPaths($paths));
    }

    /** @return list<string> */
    public function clean(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /**
     * `checkout -B <branch> origin/<branch>`.
     *
     * @return list<string>
     */
    public function switchBranch(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function writeTree(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function keepBackup(string $checkout, string $commit): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::objectName($commit)]);
    }

    /** @return list<string> */
    public function deleteHead(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function readTree(string $checkout, string $tree): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::objectName($tree)]);
    }

    /** @return list<string> */
    public function merge(string $checkout, string $branch, string $name, string $email): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch), self::identity($name), self::identity($email)]);
    }

    /** @return list<string> */
    public function mergeFastForward(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function abortMerge(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function headIsAncestorOf(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function unmergedPaths(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function stagedPaths(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function changedPaths(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function incomingPaths(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function treePaths(string $checkout, string $branch): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function indexPaths(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /** @return list<string> */
    public function untrackedPaths(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /**
     * @param  array<int, string>  $paths  checkout-relative
     * @return list<string>
     */
    public function trackedAmong(string $checkout, array $paths): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, self::checkoutPaths($paths));
    }

    /** @return list<string> */
    public function addAll(string $checkout): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout);
    }

    /**
     * Commits what is staged with the engine's own message.
     *
     * @return list<string>
     */
    public function commit(string $checkout, string $name, string $email): array
    {
        return $this->inCheckout(__FUNCTION__, $checkout, [self::identity($name), self::identity($email)]);
    }

    /** @return list<string> */
    public function push(string $checkout, GitRemote $remote, string $branch): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function originHeads(string $checkout, GitRemote $remote): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote);
    }

    /** @return list<string> */
    public function originHead(string $checkout, GitRemote $remote, string $branch): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote, [self::ref($branch)]);
    }

    /** @return list<string> */
    public function fetchTags(string $checkout, GitRemote $remote): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote);
    }

    /** @return list<string> */
    public function fetchUnshallow(string $checkout, GitRemote $remote): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote);
    }

    /** @return list<string> */
    public function fetchShallow(string $checkout, GitRemote $remote, string $ref): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote, [self::ref($ref)]);
    }

    /** @return list<string> */
    public function deepen(string $checkout, GitRemote $remote, int $commits, string $branch): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote, [HostValues::positive($commits, 'commit count'), self::ref($branch)]);
    }

    /** @return list<string> */
    public function fetchOrigin(string $checkout, GitRemote $remote): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote);
    }

    /** @return list<string> */
    public function fetchBranch(string $checkout, GitRemote $remote, string $branch): array
    {
        return $this->reaching(__FUNCTION__, $checkout, $remote, [self::ref($branch)]);
    }

    /**
     * `ls-remote --heads` of a URL, outside any checkout; the credentials lie in the home.
     *
     * @return list<string>
     */
    public function headsAt(GitRemote $remote, string $url): array
    {
        return $this->onHost(__FUNCTION__, [...$this->reachedWith($remote), self::remoteUrl($url), ...$this->pins($remote)]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function inCheckout(string $action, string $checkout, array $values = []): array
    {
        return $this->onHost($action, [Arguments::path($checkout), ...$values]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function reaching(string $action, string $checkout, GitRemote $remote, array $values = []): array
    {
        return $this->onHost($action, [Arguments::path($checkout), ...$this->reachedWith($remote), ...$values, ...$this->pins($remote)]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function onHost(string $action, array $values): array
    {
        return Root::action(self::AREA, $action, [$this->username, ...$values], true);
    }

    /** @return list<string> */
    private function reachedWith(GitRemote $remote): array
    {
        return [
            self::credential($remote->askPass),
            self::credential($remote->sshKey),
            self::credential($remote->knownHosts),
            $remote->overHttp11 ? '1' : '0',
        ];
    }

    /** @return list<string> */
    private function pins(GitRemote $remote): array
    {
        return array_map(self::pin(...), $remote->pins);
    }

    private static function credential(?string $path): string
    {
        return $path === null ? '' : Arguments::path($path);
    }

    private static function pin(string $pin): string
    {
        if (preg_match(self::PIN, $pin) !== 1) {
            throw InvalidArgument::of('address pin', $pin);
        }

        return $pin;
    }

    private static function ref(string $ref): string
    {
        if (! Ref::isValidName($ref)) {
            throw InvalidArgument::of('git ref', $ref);
        }

        return $ref;
    }

    private static function objectName(string $name): string
    {
        if (preg_match(self::OBJECT_NAME, $name) !== 1) {
            throw InvalidArgument::of('git object name', $name);
        }

        return $name;
    }

    private static function configKey(string $key): string
    {
        if (in_array($key, self::CONFIG_KEYS, true)) {
            return $key;
        }
        if (preg_match(self::BRANCH_MERGE_KEY, $key, $match) !== 1) {
            throw InvalidArgument::of('git config key', $key);
        }
        self::ref($match[1]);

        return $key;
    }

    private static function remoteUrl(string $url): string
    {
        if (! str_contains($url, ':')) {
            throw InvalidArgument::of('repository URL', $url);
        }

        return Arguments::operand($url);
    }

    private static function identity(string $value): string
    {
        if ($value === '' || preg_match('~[\x00\n\r]~', $value) === 1) {
            throw InvalidArgument::of('commit identity', $value);
        }

        return $value;
    }

    /**
     * @param  array<int, string>  $paths
     * @return list<string>
     */
    private static function checkoutPaths(array $paths): array
    {
        return array_map(self::checkoutPath(...), array_values($paths));
    }

    private static function checkoutPath(string $path): string
    {
        if ($path === '' || str_starts_with($path, '/') || preg_match('~[\x00\n\r]~', $path) === 1 || in_array('..', explode('/', $path), true)) {
            throw InvalidArgument::of('checkout path', $path);
        }

        return $path;
    }
}
