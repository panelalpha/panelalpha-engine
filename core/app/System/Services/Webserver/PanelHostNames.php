<?php

namespace App\System\Services\Webserver;

use App\Lib\Domains\DomainPlan;
use App\Lib\Ssl\EngineAddressSettings;
use App\Models\Setting;
use App\Models\User;
use App\System\Project\Dind\Networking;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The host names the catch-all on 80/443 still hands to the panel. An address (any IPv4 or bracketed IPv6 literal)
 * always reaches it, and so do the names this list gives: `localhost`, the host of `APP_URL` and the engine's own
 * name (`cert_domain`, else `<dashed IPv4>.panelalpha.direct`). Every other name the server has no vhost for gets a
 * 404, so a domain that was removed or changed stops answering instead of showing the panel.
 *
 * The panel's own domains are not listed: they are domains of the panel project, with vhosts of their own.
 *
 * Once the panel project has a main domain, the engine's names send a visitor there ({@see redirected()}), so a panel
 * moved off the server's own name by Change Domain does not keep answering on the engine's name and certificate.
 */
final class PanelHostNames
{
    /** A scheme, a host and a port, nothing that could end the nginx directive the URL is written into. */
    private const URL = '#^https?://[a-z0-9.-]+(:[0-9]{1,5})?$#i';

    private const HOSTNAME = '/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/';

    /** @return list<string> */
    public static function current(): array
    {
        try {
            $certDomain = Setting::get(EngineAddressSettings::CERT_DOMAIN);
            $defaultIpv4 = Setting::get('default_ipv4');
        } catch (Throwable $e) {
            Log::warning('Could not read the engine name for the panel catch-all; only its addresses and APP_URL reach the panel.', [
                'error' => $e->getMessage(),
            ]);
            $certDomain = $defaultIpv4 = null;
        }

        return self::of((string) config('app.url'), is_string($certDomain) ? $certDomain : null, is_string($defaultIpv4) ? $defaultIpv4 : null);
    }

    /**
     * The panel project's public URL, which the engine's names redirect to; null without a panel project, or one
     * with no main domain yet.
     */
    public static function panelUrl(): ?string
    {
        $username = config('env.APP_LITE_PROXY_CA_HOST');
        if (! is_string($username) || $username === '') {
            return null;
        }

        try {
            $panel = User::findByUsername($username);

            return $panel === null ? null : Networking::publicUrlOf($panel);
        } catch (Throwable $e) {
            Log::warning('Could not read the panel\'s address for the catch-all; the engine\'s names show the panel.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Whether $user is the panel project the catch-all hands the engine's names to. */
    public static function isPanel(User $user): bool
    {
        $username = config('env.APP_LITE_PROXY_CA_HOST');

        return (bool) config('env.APP_LITE_PROXY_ENABLED') && is_string($username) && $username !== '' && $username === $user->username;
    }

    /**
     * Of $names, the ones the catch-all redirects to $panelUrl rather than showing the panel under: every name but
     * `localhost`, an address, and the panel URL's own host. None without a panel URL.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function redirected(array $names, ?string $panelUrl): array
    {
        $panelHost = $panelUrl === null ? null : parse_url($panelUrl, PHP_URL_HOST);
        if (! is_string($panelHost) || $panelHost === '' || preg_match(self::URL, $panelUrl) !== 1) {
            return [];
        }
        $panelHost = rtrim(strtolower($panelHost), '.');

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => $name !== 'localhost' && $name !== $panelHost && filter_var($name, FILTER_VALIDATE_IP) === false
        ));
    }

    /** @return list<string> */
    public static function of(string $appUrl, ?string $certDomain, ?string $defaultIpv4): array
    {
        $names = ['localhost'];

        $host = parse_url(trim($appUrl), PHP_URL_HOST);
        if (is_string($host)) {
            $names[] = $host;
        }

        $base = DomainPlan::engineName(['cert_domain' => $certDomain, 'default_ipv4' => $defaultIpv4]);
        if ($base !== null) {
            $names[] = $base;
        }

        $names = array_map(static fn (string $name): string => rtrim(strtolower(trim($name)), '.'), $names);

        // A literal only: an address is matched by the catch-all's own patterns, and a value that is no host name
        // never reaches the nginx config it is written into.
        return array_values(array_unique(array_filter(
            $names,
            static fn (string $name): bool => $name === 'localhost' || preg_match(self::HOSTNAME, $name) === 1
        )));
    }
}
