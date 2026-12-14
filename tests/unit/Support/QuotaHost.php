<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The host's accounts and their inode quotas as the kernel keeps them: by uid, not by name. userdel leaves the quota
 * on the uid and useradd hands out the lowest free uid again, so the next account can inherit an earlier one's quota.
 */
final class QuotaHost
{
    private const FIRST_UID = 1000;

    /** @var array<string, int> name => uid */
    private array $accounts = [];

    /** @var array<int, int> uid => inode limit, 0 for none */
    private array $inodeLimits = [];

    /** @var array<int, int> uid => inodes used */
    private array $inodesUsed = [];

    /** @var list<string> every broker request, as `area.action` with its values */
    public array $requests = [];

    public function uidOf(string $name): ?int
    {
        return $this->accounts[$name] ?? null;
    }

    public function inodeLimit(int $uid): int
    {
        return $this->inodeLimits[$uid] ?? 0;
    }

    public function limitInodes(int $uid, int $inodes): void
    {
        $this->inodeLimits[$uid] = $inodes;
    }

    /** A file the account writes itself, which the kernel counts against its uid's quota. */
    public function writeAs(string $name): void
    {
        $uid = $this->uidOf($name) ?? throw new RuntimeException("no account '{$name}'");
        $used = $this->inodesUsed[$uid] ?? 0;
        $limit = $this->inodeLimit($uid);
        if ($limit > 0 && $used + 1 > $limit) {
            throw new RuntimeException("touch: cannot touch './php_error.log': Disk quota exceeded");
        }
        $this->inodesUsed[$uid] = $used + 1;
    }

    public function addAccount(string $name): int
    {
        $uid = self::FIRST_UID;
        while (in_array($uid, $this->accounts, true)) {
            $uid++;
        }
        $this->accounts[$name] = $uid;
        $this->inodesUsed[$uid] = 0;

        return $uid;
    }

    /** userdel: the account goes, its quota stays on the uid. */
    public function removeAccount(string $name): void
    {
        unset($this->accounts[$name]);
    }

    /**
     * The answer to a root broker request, or null for a command this host does not keep.
     *
     * @param  list<string>  $cmd
     */
    public function answer(array $cmd): ?Process
    {
        $action = LocalRoot::action($cmd);
        if ($action === null || ! str_starts_with($action, 'users.')) {
            return $action === 'files.diskFree' ? FakeProcess::ok($this->diskFree()) : null;
        }
        $values = LocalRoot::values($cmd);
        $this->requests[] = trim($action.' '.implode(' ', $values));
        $name = $values[0];

        switch ($action) {
            case 'users.create':
                $this->addAccount($name);

                return FakeProcess::ok();
            case 'users.uid':
            case 'users.gid':
                $uid = $this->uidOf($name);

                return $uid === null ? FakeProcess::failed('', 1) : FakeProcess::ok($uid."\n");
            case 'users.delete':
                $this->removeAccount($name);

                return FakeProcess::ok();
            case 'users.setQuota':
                $uid = $this->uidOf($name);
                if ($uid === null) {
                    return FakeProcess::failed("pa-root: refused: no hosting account '{$name}'", 77);
                }
                $this->inodeLimits[$uid] = (int) $values[2];

                return FakeProcess::ok();
        }

        return FakeProcess::ok();
    }

    private function diskFree(): string
    {
        return "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 100000 1000 99000 1% /home\n";
    }
}
