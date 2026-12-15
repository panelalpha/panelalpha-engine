<?php

namespace App\Lib\Domains;

use App\Models\Domain;
use App\Models\Tunnel;

/** Whether the PanelAlpha Online proxy can reach the address a tunnel forwards to; probes nothing. */
final class TunnelReachability
{
    /** @return list<string> */
    public static function warnings(Tunnel $tunnel): array
    {
        if ($tunnel->provider !== Tunnel::PROVIDER_PANELALPHA) {
            return [];
        }

        $warnings = [];
        $target = $tunnel->getDetails()['target_ip'] ?? null;
        if (is_string($target) && self::isPrivate($target)) {
            $warnings[] = "The PanelAlpha Online proxy forwards https://{$tunnel->hostname}/ to {$target}, an address it cannot reach "
                .'from the internet, so the URL will not answer. Set default_ipv4 to a public address of this host, or use a '
                .'Cloudflare tunnel, which this host dials out to.';
        }
        // A Cloudflare tunnel falls back to port 80 for such a domain; the proxy asks port 443, where it has no site.
        $domain = $tunnel->domain;
        if ($domain instanceof Domain && ! $domain->sslEnabled()) {
            $warnings[] = "{$domain->domain} has SSL turned off, so this host serves it on port 80 only and "
                ."https://{$tunnel->hostname}/ will not answer with the site. Add the domain again with SSL to use the tunnel.";
        }

        return $warnings;
    }

    private static function isPrivate(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
