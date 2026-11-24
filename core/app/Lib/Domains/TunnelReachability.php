<?php

namespace App\Lib\Domains;

use App\Models\Tunnel;

/** Whether the PanelAlpha Online proxy can reach the address a tunnel forwards to; probes nothing. */
final class TunnelReachability
{
    /** @return list<string> */
    public static function warnings(Tunnel $tunnel): array
    {
        $target = $tunnel->getDetails()['target_ip'] ?? null;
        if ($tunnel->provider !== Tunnel::PROVIDER_PANELALPHA || ! is_string($target) || ! self::isPrivate($target)) {
            return [];
        }

        return ["The PanelAlpha Online proxy forwards https://{$tunnel->hostname}/ to {$target}, an address it cannot reach "
            .'from the internet, so the URL will not answer. Set default_ipv4 to a public address of this host, or use a '
            .'Cloudflare tunnel, which this host dials out to.'];
    }

    private static function isPrivate(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
