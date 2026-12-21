<?php

namespace App\Lib\Deploy\Inspect;

use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\AsAccount;

/**
 * A git read of a project's own files, run as the account where its code runs: a checkout's .git, includes and
 * links are the tenant's, and on the host they would reach every other home.
 */
final readonly class AccountGitRead
{
    private const int TIMEOUT = 10;

    private function __construct(private AsAccount $account) {}

    public static function of(User $user): self
    {
        return new self(new AsAccount(new Project(app(System::class), $user)));
    }

    /** @param  list<string>  $args */
    public function __invoke(string $dir, array $args): ?string
    {
        try {
            $out = trim($this->account->execQuiet(['git', '-C', $dir, ...$args], self::TIMEOUT));
        } catch (\Throwable) {
            return null;
        }

        return $out === '' ? null : $out;
    }
}
