<?php

namespace App\System\Services\Webserver;

use App\Models\User;

/**
 * The address a project's rule listens on: `*`, or one its project binds. The rule is written into the shared proxy
 * config as `listen <ip>:<port>`, and an address the host does not hold fails `nginx -t`, and with it every site's
 * reload on the host. System rules are not limited.
 */
final class ProxyRuleListenIp
{
    public const REFUSAL = 'The listen address must be "*" or one of the project\'s own addresses.';

    /** Why this owner may not listen on the address, or null when it may. */
    public static function refusal(?string $ownerScope, ?string $username, string $listenIp): ?string
    {
        if ($ownerScope === 'system' || trim($listenIp) === '*') {
            return null;
        }

        /** @var ?User $user */
        $user = $username === null || $username === '' ? null : User::query()->where('username', $username)->first();
        if ($user === null) {
            return self::REFUSAL;
        }

        $wanted = @inet_pton(trim($listenIp));
        $ips = $user->getBindIpAddresses();
        foreach ([...$ips['ipv4'], ...$ips['ipv6']] as $ip) {
            if ($wanted !== false && @inet_pton($ip) === $wanted) {
                return null;
            }
        }

        return self::REFUSAL;
    }
}
