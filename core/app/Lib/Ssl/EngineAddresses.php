<?php

namespace App\Lib\Ssl;

use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use Closure;

/**
 * Whether a domain's DNS reaches this engine: an A record on one of the project's public addresses or the engine's
 * default one. Asked before an HTTP-01 order, as an order for a name that resolves elsewhere only spends a failure.
 */
final class EngineAddresses
{
    /**
     * @param  Closure(string): list<string>  $resolveIpv4  the A records of a name
     */
    public static function pointsHere(Domain $domain, Closure $resolveIpv4): bool
    {
        $resolved = $resolveIpv4((string) $domain->domain);

        return array_intersect($resolved, self::of($domain)) !== [];
    }

    /**
     * @return list<string>
     */
    public static function of(Domain $domain): array
    {
        $user = $domain->user;
        $public = $user instanceof User ? $user->getIpAddresses()['ipv4'] : [];

        return array_values(array_filter([...$public, trim((string) Setting::get('default_ipv4'))]));
    }

    /**
     * @return list<string>
     */
    public static function systemResolver(string $host): array
    {
        $addresses = gethostbynamel($host);

        return $addresses === false ? [] : $addresses;
    }
}
