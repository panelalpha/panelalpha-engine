<?php

namespace App\System\Project;

use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Services\Exim;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * A failed site password from the project's own account, as a Cloudflare tunnel's cloudflared sends every visitor's:
 * marked for sites-http to leave out of the site-password jail's log, so a visitor's guesses do not ban the tunnel.
 * A failure from any other account is logged and banned like any visitor's.
 */
final class SitePasswordOwnAccount
{
    public const HEADER = 'X-PA-Site-Own-Account';

    private const CACHE_PREFIX = 'site-password-own-account:';

    private const CACHE_SECONDS = 60;

    /**
     * @template T of Response
     *
     * @param  T  $failure
     * @return T
     */
    public static function marked(User $user, ?string $caller, Response $failure): Response
    {
        if (self::isOwn($user, $caller)) {
            $failure->headers->set(self::HEADER, '1');
        }

        return $failure;
    }

    private static function isOwn(User $user, ?string $caller): bool
    {
        if ($caller === null || filter_var($caller, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $own = self::accountAddress((string) $user->username);

        return $own !== null && $own === $caller;
    }

    /** Only an address that was found is kept: a lookup that failed says nothing about where the account is. */
    private static function accountAddress(string $username): ?string
    {
        $known = Cache::get(self::CACHE_PREFIX.$username);
        if (is_string($known) && $known !== '') {
            return $known;
        }

        $address = self::lookUp($username);
        if ($address !== null) {
            Cache::put(self::CACHE_PREFIX.$username, $address, self::CACHE_SECONDS);
        }

        return $address;
    }

    private static function lookUp(string $username): ?string
    {
        $process = app(System::class)->runProcess(Privileged::docker()->containerNetworks($username), [], 30);

        return $process->getExitCode() === 0 ? Exim::senderAddress($process->getOutput()) : null;
    }
}
