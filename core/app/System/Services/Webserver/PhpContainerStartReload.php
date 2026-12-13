<?php

namespace App\System\Services\Webserver;

use App\Console\Commands\Users\CheckAccountMapping;
use App\Models\User;
use App\System;
use App\System\AccountContainers;
use Illuminate\Support\Facades\Cache;

/**
 * (Open)LiteSpeed reaches a PHP hosting account's lsphp at `<account>:<port>`, and resolves that name only when it
 * loads its configuration. An account container that comes back on another address (compose down/up, a recreate by
 * {@see CheckAccountMapping}, an operator's `docker compose up`) is then answered 503 until
 * the next reload. So once a minute: when a PHP hosting account's container started after the last start seen, the
 * webserver that serves PHP reloads once. A plain restart keeps the address and costs one needless graceful reload.
 */
final class PhpContainerStartReload
{
    public const LAST_START_KEY = 'webserver:php-container-last-start';

    /** @var \Closure(string): bool */
    private \Closure $isPhpHosting;

    /**
     * @param  ?\Closure(string): bool  $isPhpHosting  whether the account of that name is a PHP hosting project
     */
    public function __construct(
        private System $system,
        ?\Closure $isPhpHosting = null,
    ) {
        $this->isPhpHosting = $isPhpHosting ?? fn (string $username): bool => $this->phpHostingAccount($username);
    }

    /**
     * @return ?list<string> the accounts whose start the reload was for, empty when none started; null when the
     *                       webserver serving PHP is not (Open)LiteSpeed or is being switched
     *
     * @throws \RuntimeException when the account containers cannot be listed; the reload of a failure throws too, and
     *                           the start is then looked at again next time
     */
    public function run(): ?array
    {
        $webserver = $this->system->webserver();
        if (! in_array($webserver->phpServingWebserver(), ['litespeed', 'openlitespeed'], true)) {
            return null;
        }
        if ($webserver->isChangeWebserverScriptRunning()) {
            return null;
        }

        $running = (new AccountContainers($this->system))->running();
        if ($running === null) {
            throw new \RuntimeException('Could not list the running account containers.');
        }

        $last = Cache::get(self::LAST_START_KEY);
        $last = is_int($last) ? $last : null;
        $newest = $last;
        $started = [];
        foreach ($running as $name => $container) {
            $startedAt = self::microseconds($container['startedAt']);
            if ($startedAt === null || ($last !== null && $startedAt <= $last) || ! ($this->isPhpHosting)($name)) {
                continue;
            }
            $started[] = $name;
            $newest = max($newest ?? $startedAt, $startedAt);
        }
        if ($started === []) {
            return [];
        }

        ($webserver->phpServerDriver() ?? $webserver->driver())->reload();
        Cache::forever(self::LAST_START_KEY, $newest);

        return $started;
    }

    /** Docker's `StartedAt` (RFC 3339 with up to nine fraction digits) in microseconds since the epoch. */
    public static function microseconds(string $startedAt): ?int
    {
        if (preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d+))?(Z|[+-]\d\d:\d\d)$/', trim($startedAt), $match) !== 1) {
            return null;
        }
        $seconds = strtotime($match[1].$match[3]);
        if ($seconds === false || $seconds <= 0) {
            return null;
        }

        return $seconds * 1_000_000 + (int) substr(str_pad($match[2], 6, '0'), 0, 6);
    }

    private function phpHostingAccount(string $username): bool
    {
        $user = User::query()->where('username', $username)->first();

        return $user instanceof User && ! $user->project($this->system)->runsInDind();
    }
}
