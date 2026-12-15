<?php

namespace App\Integrations\Tunnels;

use App\Integrations\Monitoring\PanelAlphaMonitoring;
use App\Lib\Apis\PanelAlpha;
use App\Lib\Apis\PanelAlpha\PanelAlphaException;
use App\Lib\Domains\AllocatedDomain;
use App\Lib\Domains\DomainAllocator;
use App\Lib\Domains\DomainPlan;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use GuzzleHttp\Exception\NetworkTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * PanelAlpha Connect: WithoutDNS names under *.panelalpha.online.
 *
 * Connect is an integration the engine *calls* — register, update, or release
 * a public label. Telemetry goes somewhere else ({@see PanelAlphaMonitoring}).
 *
 * POST create-only; PUT/DELETE require full path FQDN and ownership on Connect.
 * Licensing answers on the same host (`connect.panelalpha.com`).
 */
class PanelAlphaConnect
{
    public const PARENT_DOMAIN = 'panelalpha.online';

    /** The configured Connect URL without its trailing slash, or '' when unset. */
    public static function base(): string
    {
        return rtrim(trim((string) config('connect.url', '')), '/');
    }

    /**
     * Whether this engine can have *.panelalpha.online names: a Connect is
     * configured and the proxy can reach the engine's public IPv4.
     */
    public static function available(): bool
    {
        return self::base() !== ''
            && DomainPlan::hasPublicIpv4(['default_ipv4' => Setting::get('default_ipv4')]);
    }

    /**
     * Connect this engine registers names with. Unlike telemetry, an empty URL throws rather than doing
     * nothing: the caller wants a name it intends to serve.
     */
    public static function endpoint(): string
    {
        $base = self::base();
        if ($base === '') {
            throw new PanelAlphaException(
                'No PanelAlpha Connect is configured (PANELALPHA_CONNECT), so *.'
                .self::PARENT_DOMAIN.' names cannot be registered.'
            );
        }

        return $base;
    }

    /**
     * Extract the single path label from a *.panelalpha.online FQDN (or bare label).
     */
    public static function pathFromHostname(string $hostname): ?string
    {
        $candidate = Str::lower(trim($hostname));
        $candidate = rtrim($candidate, '.');
        $suffix = '.'.self::PARENT_DOMAIN;
        if (Str::endsWith($candidate, $suffix)) {
            $candidate = Str::beforeLast($candidate, $suffix);
        } elseif ($candidate === self::PARENT_DOMAIN) {
            return null;
        } elseif (Str::contains($candidate, '.')) {
            // Other parents are not supported yet.
            return null;
        }

        $candidate = trim($candidate, '.');
        if ($candidate === '' || Str::contains($candidate, '.')) {
            return null;
        }
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $candidate)) {
            return null;
        }

        return $candidate;
    }

    public static function assertPanelAlphaOnlineHostname(string $hostname): string
    {
        $path = self::pathFromHostname($hostname);
        if ($path === null) {
            throw new PanelAlphaException(
                'Hostname must be a single label under *.'.self::PARENT_DOMAIN
                ." (got '{$hostname}')."
            );
        }

        return $path;
    }

    public static function pathFqdnFromHostname(string $hostname): string
    {
        $path = self::assertPanelAlphaOnlineHostname($hostname);

        return $path.'.'.self::PARENT_DOMAIN;
    }

    /**
     * Register {path}.panelalpha.online → target_domain @ target_ip via the Connect proxy.
     *
     * @return array{
     *   path: string,
     *   path_fqdn: string,
     *   wdns_site_id: ?int,
     *   valid_until: ?string,
     *   raw: array<string, mixed>
     * }
     */
    public function createSite(string $targetDomain, string $targetIp, string $path): array
    {
        $targetDomain = strtolower(trim($targetDomain));
        $targetIp = trim($targetIp);
        $path = self::assertPanelAlphaOnlineHostname($path);

        if ($targetDomain === '') {
            throw new PanelAlphaException('target_domain is required.');
        }
        if ($targetIp === '' || filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new PanelAlphaException(
                "A valid public IPv4 (default_ipv4) is required to create a PanelAlpha Online tunnel (got '{$targetIp}')."
            );
        }

        $url = self::endpoint().'/api/without-dns/sites';
        $payload = [
            'target_domain' => $targetDomain,
            'target_ip' => $targetIp,
            'path' => $path,
            'plugin' => 'PanelAlpha',
        ];

        $response = $this->send('create', fn (PendingRequest $http) => $http->post($url, $payload), $path.'.'.self::PARENT_DOMAIN);

        return $this->parseSuccessBody($response, $path, 'create');
    }

    /**
     * Update targets for an owned *.panelalpha.online site (FQDN in URL).
     *
     * @return array{
     *   path: string,
     *   path_fqdn: string,
     *   wdns_site_id: ?int,
     *   valid_until: ?string,
     *   raw: array<string, mixed>
     * }
     */
    public function updateSite(string $pathFqdn, string $targetDomain, string $targetIp): array
    {
        $pathFqdn = self::pathFqdnFromHostname($pathFqdn);
        $path = self::assertPanelAlphaOnlineHostname($pathFqdn);
        $targetDomain = strtolower(trim($targetDomain));
        $targetIp = trim($targetIp);

        if ($targetDomain === '') {
            throw new PanelAlphaException('target_domain is required.');
        }
        if ($targetIp === '' || filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new PanelAlphaException(
                "A valid public IPv4 (default_ipv4) is required to update a PanelAlpha Online tunnel (got '{$targetIp}')."
            );
        }

        $url = self::endpoint().'/api/without-dns/sites/'.rawurlencode($pathFqdn);
        $response = $this->send('update', fn (PendingRequest $http) => $http->put($url, [
            'target_domain' => $targetDomain,
            'target_ip' => $targetIp,
            'plugin' => 'PanelAlpha',
        ]));

        return $this->parseSuccessBody($response, $path, 'update');
    }

    /**
     * Delete an owned *.panelalpha.online site (FQDN in URL).
     */
    public function deleteSite(string $pathFqdn): void
    {
        $pathFqdn = self::pathFqdnFromHostname($pathFqdn);
        $url = self::endpoint().'/api/without-dns/sites/'.rawurlencode($pathFqdn);

        $response = $this->send('delete', fn (PendingRequest $http) => $http->delete($url));
        if ($response->status() === 204 || $response->status() === 404) {
            return;
        }

        $body = $response->json();
        $message = is_array($body) && is_string($body['message'] ?? null)
            ? $body['message']
            : 'delete failed';
        throw new PanelAlphaException(
            "PanelAlpha Online delete failed: {$message} (HTTP {$response->status()}).",
            $response->status()
        );
    }

    /**
     * Is this a PanelAlpha Online name attached to the project domain that already carries it? WithoutDNS
     * forwards with `Host: <target domain>`, so only then does the application see its public name; attached to
     * another local domain it installs under a name nobody types and redirects visitors into a loop.
     */
    public static function servesItsOwnPublicName(
        string $domainName,
        string $hostname,
        string $provider
    ): bool {
        return strtolower(trim($provider)) === Tunnel::PROVIDER_PANELALPHA
            && strtolower(trim($domainName)) === strtolower(trim($hostname));
    }

    /**
     * Addresses the *.panelalpha.online front connects from (config
     * connect.front_addresses). Anything that is not an IP or CIDR is dropped,
     * since each one is written into nginx as set_real_ip_from.
     *
     * @return list<string>
     */
    public static function frontAddresses(): array
    {
        $raw = preg_split('/[\s,]+/', (string) config('connect.front_addresses', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $valid = [];
        foreach ($raw as $entry) {
            [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $max = str_contains($ip, ':') ? 128 : 32;
            if ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix > $max)) {
                continue;
            }
            $valid[] = $entry;
        }

        return array_values(array_unique($valid));
    }

    /**
     * The front's addresses when the front serves this domain (a
     * *.panelalpha.online name, or one of its tunnels points here), else none.
     *
     * @return list<string>
     */
    public static function trustedFrontsFor(Domain $domain): array
    {
        $suffix = '.'.self::PARENT_DOMAIN;
        $behindFront = false;
        foreach ([$domain->domain, ...$domain->getAliases()] as $name) {
            if (Str::endsWith(strtolower(rtrim(trim((string) $name), '.')), $suffix)) {
                $behindFront = true;
                break;
            }
        }
        if (! $behindFront && $domain->exists) {
            $behindFront = $domain->tunnels()->where('provider', Tunnel::PROVIDER_PANELALPHA)->exists();
        }

        return $behindFront ? self::frontAddresses() : [];
    }

    /**
     * Register *.panelalpha.online via Connect's WithoutDNS proxy (no DinD / CF token).
     * Caller must have already run {@see TunnelManager::assertCreatable}.
     *
     * The name is forwarded as its own Host: on the domain of the same name
     * that is the domain, and a sibling (`api-<name>`) reaches the app as the
     * name its visitor typed. A preview is forwarded as the domain instead, so
     * an app that canonicalises its host (WordPress) answers rather than
     * redirecting to a domain that does not resolve yet; the proxy rewrites
     * the domain to the tunnel name in the answer's links, headers and cookies.
     */
    public static function createTunnel(User $user, Domain $domain, string $hostname, bool $forwardDomain = false): Tunnel
    {
        $path = self::assertPanelAlphaOnlineHostname($hostname);

        $targetIp = self::targetIpv4();

        $targetDomain = $forwardDomain ? strtolower(trim((string) $domain->domain)) : self::pathFqdnFromHostname($hostname);
        $connect = new self;
        $created = $connect->createSite($targetDomain, $targetIp, $path);
        $requested = $path.'.'.self::PARENT_DOMAIN;
        if ($created['path_fqdn'] !== $requested) {
            self::forgetUnrequestedSite($connect, $created['path_fqdn'], $requested);

            throw new PanelAlphaException("Hostname '{$requested}' is already in use.");
        }

        return self::recordPanelAlphaTunnel($user, $domain, $created + ['target_ip' => $targetIp, 'target_domain' => $targetDomain]);
    }

    /**
     * The address the proxy forwards a tunnel to. A private one is refused: the proxy cannot reach it, so the name
     * would only ever show the proxy's error page.
     */
    public static function targetIpv4(): string
    {
        $targetIp = trim((string) Setting::get('default_ipv4'));
        if ($targetIp === '' || filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new PanelAlphaException(
                'default_ipv4 must be set to a valid IPv4 before creating a PanelAlpha Online tunnel.'
            );
        }
        if (! DomainPlan::hasPublicIpv4(['default_ipv4' => $targetIp])) {
            throw new PanelAlphaException(
                "PanelAlpha Online tunnels need a public IPv4 on this engine, and default_ipv4 is {$targetIp}, an "
                .'address the proxy cannot reach from the internet. Set default_ipv4 to a public address of this host, '
                .'or use a Cloudflare tunnel, which this host dials out to.'
            );
        }

        return $targetIp;
    }

    /**
     * The proxy registered another name than the one asked for (it invents a suffix when the name is being taken at
     * the same moment). Nobody asked for that name, so it is not kept.
     */
    private static function forgetUnrequestedSite(self $connect, string $registered, string $requested): void
    {
        try {
            $connect->deleteSite($registered);
        } catch (PanelAlphaException $e) {
            Log::warning('PanelAlpha Online registered another name than requested and could not delete it', [
                'requested' => $requested,
                'registered' => $registered,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Write the row for a panelalpha.online name the proxy has already registered. Separate because a project
     * create allocates the name before there is a domain, so a taken label can still be replaced; {@see
     * DomainAllocator} does the buying, this the recording.
     *
     * @param  array{path: string, path_fqdn: string, wdns_site_id?: ?int, valid_until?: ?string, target_ip: string, target_domain?: string}  $created
     */
    public static function recordPanelAlphaTunnel(User $user, Domain $domain, array $created): Tunnel
    {
        $details = [
            'path' => $created['path'],
            'target_ip' => $created['target_ip'],
        ];
        if (($created['target_domain'] ?? $created['path_fqdn']) !== $created['path_fqdn']) {
            $details['target_domain'] = $created['target_domain'];
        }
        if (($created['wdns_site_id'] ?? null) !== null) {
            $details['wdns_site_id'] = $created['wdns_site_id'];
        }
        if (($created['valid_until'] ?? null) !== null) {
            $details['valid_until'] = $created['valid_until'];
        }

        return Tunnel::create([
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => $created['path_fqdn'],
            'details' => $details,
        ]);
    }

    /**
     * Best-effort remote DELETE; local DB row is the caller's responsibility.
     */
    public static function deleteTunnelRemote(Tunnel $tunnel): void
    {
        try {
            (new self)->deleteSite($tunnel->hostname);
        } catch (PanelAlphaException $e) {
            Log::warning('PanelAlpha Online remote delete failed; removing local tunnel row', [
                'hostname' => $tunnel->hostname,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Every *.panelalpha.online site a project holds goes back to the proxy,
     * which counts it against a quota the whole engine shares; its tunnel row goes with it.
     */
    public static function releaseProjectSites(User $user): void
    {
        $tunnels = Tunnel::query()
            ->where('user_id', $user->id)
            ->where('provider', Tunnel::PROVIDER_PANELALPHA)
            ->get();
        foreach ($tunnels as $tunnel) {
            self::releaseSite($tunnel->hostname);
            $tunnel->delete();
        }
    }

    /** A name bought for a project or copy that was then never created goes back to the proxy. */
    public static function releaseAllocated(AllocatedDomain $allocated): void
    {
        if ($allocated->tunnelProvider === Tunnel::PROVIDER_PANELALPHA && $allocated->allocation !== null) {
            self::releaseSite($allocated->allocation['path_fqdn']);
        }
    }

    /** Best-effort: a proxy that refuses or cannot be reached is logged, and the caller carries on. */
    private static function releaseSite(string $pathFqdn): void
    {
        try {
            (new self)->deleteSite($pathFqdn);
        } catch (\Throwable $e) {
            Log::warning("Could not release the PanelAlpha Online site {$pathFqdn}: ".$e->getMessage());
        }
    }

    /**
     * A Connect that cannot be reached fails like one that refuses. A create that was sent but never answered
     * may still have registered its label on Connect, so the label given up on is logged.
     *
     * @param  callable(PendingRequest): Response  $request
     */
    private function send(string $action, callable $request, ?string $registering = null): Response
    {
        try {
            return $request(PanelAlpha::http());
        } catch (ConnectionException $e) {
            $reason = rtrim(trim((string) strtok($e->getMessage(), "\n")), '.');
            if ($registering !== null && $e->getPrevious() instanceof NetworkTimeoutException) {
                Log::warning("PanelAlpha Connect timed out while registering {$registering}, so it may hold that label although this engine gave up on it.");
            }

            throw new PanelAlphaException("PanelAlpha Online {$action} failed: PanelAlpha Connect could not be reached ({$reason}).", previous: $e);
        }
    }

    /**
     * @return array{
     *   path: string,
     *   path_fqdn: string,
     *   wdns_site_id: ?int,
     *   valid_until: ?string,
     *   raw: array<string, mixed>
     * }
     */
    private function parseSuccessBody(Response $response, string $path, string $action): array
    {
        $body = $response->json();
        if (! is_array($body)) {
            throw new PanelAlphaException(
                "PanelAlpha Online {$action} failed: invalid JSON response"
                .' (HTTP '.$response->status().').',
                $response->status()
            );
        }

        if (($body['status'] ?? null) !== 'success') {
            $message = is_string($body['message'] ?? null)
                ? $body['message']
                : (is_string($body['error'] ?? null) ? $body['error'] : "{$action} failed");
            throw new PanelAlphaException(
                "PanelAlpha Online {$action} failed: {$message} (HTTP {$response->status()}).",
                $response->status()
            );
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $siteId = $data['model']['id'] ?? $data['id'] ?? null;
        $wdnsSiteId = is_numeric($siteId) ? (int) $siteId : null;
        $returnedPath = isset($data['path']) ? Str::lower((string) $data['path']) : '';
        $pathFqdn = $path.'.'.self::PARENT_DOMAIN;
        if ($returnedPath !== '' && Str::endsWith($returnedPath, '.'.self::PARENT_DOMAIN)) {
            $pathFqdn = $returnedPath;
        } elseif ($returnedPath === $path) {
            $pathFqdn = $path.'.'.self::PARENT_DOMAIN;
        }

        $validUntil = null;
        if (isset($data['valid_until']) && is_string($data['valid_until']) && $data['valid_until'] !== '') {
            $validUntil = $data['valid_until'];
        }

        return [
            'path' => $path,
            'path_fqdn' => $pathFqdn,
            'wdns_site_id' => $wdnsSiteId,
            'valid_until' => $validUntil,
            'raw' => $body,
        ];
    }
}
