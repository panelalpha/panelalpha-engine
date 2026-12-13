<?php

namespace App\Integrations\Tunnels;

use App\Lib\Apis\Cloudflare as CloudflareApi;
use App\Lib\Apis\Cloudflare\CloudflareException;
use App\Lib\Apis\Cloudflare\CloudflareFailure;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project\Dind;
use App\System\Project\MaintenanceMode;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Tunnel orchestration for DinD projects.
 *
 * Token, remote cfd_tunnel, DNS CNAME, ingress from ProxyRules, and cloudflared
 * as an account service. Public hostname rows live in `tunnels`; PanelAlpha Online
 * is {@see PanelAlphaConnect}, dispatched by {@see TunnelManager}.
 *
 * Cloudflare refusing or failing a call is a {@see CloudflareFailure} or a
 * ProblemException naming the token permission that call needs.
 */
class Cloudflare
{
    /** The account service that runs cloudflared. */
    private const CONNECTOR = 'cloudflared';

    /** The token permissions the calls need, as Cloudflare's dashboard names them. */
    private const TUNNEL_EDIT = 'Account · Cloudflare Tunnel · Edit';

    private const ZONE_READ = 'Zone · Zone · Read';

    private const DNS_EDIT = 'Zone · DNS · Edit';

    public static function tunnelName(string $username): string
    {
        return 'panelalpha-'.$username;
    }

    public static function clientFor(User $user): CloudflareApi
    {
        $token = $user->getCloudflareApiToken();
        if ($token === null) {
            throw new CloudflareException(
                "Project '{$user->username}' has no Cloudflare API token; set its cloudflare-api-token setting first."
            );
        }

        return new CloudflareApi($token);
    }

    /**
     * Validate token, cache account id, persist encrypted token.
     *
     * @return array{account_id: string, account_name: string}
     */
    public static function setApiToken(User $user, string $apiToken): array
    {
        $apiToken = trim($apiToken);
        if ($apiToken === '') {
            throw new CloudflareException('Cloudflare API token must not be empty.');
        }

        $client = new CloudflareApi($apiToken);
        $account = $client->resolveAccount();

        $user->setDetails([
            'cloudflare_api_token' => $apiToken,
            'cloudflare_account_id' => $account['id'],
        ]);
        $user->save();

        return [
            'account_id' => $account['id'],
            'account_name' => $account['name'],
        ];
    }

    /**
     * Ensure a remotely-managed tunnel exists and cloudflared is running in DinD.
     *
     * @return array{tunnel_id: string, tunnel_token: string, account_id: string, created: bool}
     */
    public static function ensureTunnel(User $user): array
    {
        $client = self::clientFor($user);
        // Before any details write: on a stored token that cannot be decoded,
        // a lookup or a new tunnel would overwrite it without the operator asking.
        if ($user->getCloudflareTunnelToken() === null && $user->hasUnreadableSecret('cloudflare_tunnel_token')) {
            Log::warning("Cloudflare tunnel token for {$user->username} cannot be decoded; tunnel sync refused");
            throw new CloudflareException(self::unreadableTunnelTokenMessage($user->username));
        }
        $accountId = $user->getCloudflareAccountId();
        if ($accountId === null) {
            $account = $client->resolveAccount();
            $accountId = $account['id'];
            $user->setDetails(['cloudflare_account_id' => $accountId]);
            $user->save();
        }

        $name = self::tunnelName($user->username);
        $tunnelId = $user->getCloudflareTunnelId();
        $tunnelToken = $user->getCloudflareTunnelToken();
        $created = false;

        if ($tunnelId === null || $tunnelToken === null) {
            $existing = $client->findTunnelByName($accountId, $name);
            if ($existing !== null) {
                $tunnelId = $existing['id'];
                $tunnelToken = $existing['token'];
            } else {
                $new = $client->createTunnel($accountId, $name);
                $tunnelId = $new['id'];
                $tunnelToken = $new['token'];
                $created = true;
            }
            $user->setDetails([
                'cloudflare_tunnel_id' => $tunnelId,
                'cloudflare_tunnel_token' => $tunnelToken,
                'cloudflare_account_id' => $accountId,
            ]);
            $user->save();
        }

        self::ensureConnectorRunning($user);

        return [
            'tunnel_id' => $tunnelId,
            'tunnel_token' => $tunnelToken,
            'account_id' => $accountId,
            'created' => $created,
        ];
    }

    public static function unreadableTunnelTokenMessage(string $username): string
    {
        return "The Cloudflare tunnel token stored for '{$username}' cannot be decoded, so its tunnel is left as it is. "
            .'Reconnect it: clear its cloudflare-api-token setting, set it again and re-create the tunnel hostnames.';
    }

    /**
     * Attach a Cloudflare public hostname to an existing local domain.
     * Caller must have already run {@see TunnelManager::assertCreatable}.
     * The zone is looked up first, so a token that cannot read it creates no tunnel.
     */
    public static function createHostname(User $user, Domain $domain, string $hostname): Tunnel
    {
        self::assertDinD($user);

        $client = self::clientFor($user);
        $zone = self::zoneFor($client, $hostname);
        $cfTunnel = self::onTunnel(fn (): array => self::ensureTunnel($user));
        try {
            $record = self::onDns(
                fn (): array => $client->ensureDnsCname($zone['id'], $hostname, $cfTunnel['tunnel_id'])
            );
        } catch (\Throwable $refused) {
            if ($cfTunnel['created']) {
                self::withdrawNewTunnel($user, $client, $cfTunnel['account_id'], $cfTunnel['tunnel_id']);
            }
            throw $refused;
        }

        $tunnel = Tunnel::create([
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'provider' => Tunnel::PROVIDER_CLOUDFLARE,
            'hostname' => $hostname,
            'details' => [
                'cloudflare_zone_id' => $zone['id'],
                'cloudflare_dns_record_id' => $record['id'],
            ],
        ]);

        self::syncFromProxyRules($user, $domain);

        return $tunnel;
    }

    /**
     * The tunnel this create made, which no hostname can reach once its DNS record is refused: stopped, deleted from the
     * account and forgotten by the project, which keeps its API token for the next attempt.
     */
    private static function withdrawNewTunnel(User $user, CloudflareApi $client, string $accountId, string $tunnelId): void
    {
        try {
            self::disableConnector($user);
        } catch (\Throwable $e) {
            Log::warning("Could not stop cloudflared for {$user->username}: ".$e->getMessage());
        }
        try {
            $client->deleteTunnel($accountId, $tunnelId);
        } catch (\Throwable $e) {
            Log::warning("Could not delete the new Cloudflare tunnel of {$user->username}: ".$e->getMessage());
        }

        $details = $user->getDetails();
        unset($details['cloudflare_tunnel_id'], $details['cloudflare_tunnel_token']);
        $user->details = $details;
        $user->save();
    }

    /**
     * Remove Cloudflare DNS + ingress for one hostname row (does not delete the DB row).
     */
    public static function teardownHostname(User $user, Tunnel $tunnel): void
    {
        $token = $user->getCloudflareApiToken();
        $accountId = $user->getCloudflareAccountId();
        $tunnelId = $user->getCloudflareTunnelId();
        if ($token === null || $accountId === null || $tunnelId === null) {
            return;
        }

        try {
            $client = new CloudflareApi($token);
            self::onDns(fn () => self::deleteDnsRecordOf($client, $tunnel));
            self::onTunnel(fn () => self::removeFromIngress($client, $accountId, $tunnelId, $tunnel->hostname));
        } catch (\Throwable $e) {
            Log::warning(
                "Cloudflare tunnel row teardown failed for {$tunnel->hostname}: ".$e->getMessage()
            );
        }
    }

    private static function deleteDnsRecordOf(CloudflareApi $client, Tunnel $tunnel): void
    {
        $details = $tunnel->getDetails();
        $zoneId = is_string($details['cloudflare_zone_id'] ?? null) ? $details['cloudflare_zone_id'] : null;
        $recordId = is_string($details['cloudflare_dns_record_id'] ?? null) ? $details['cloudflare_dns_record_id'] : null;

        if ($zoneId && $recordId) {
            $client->deleteDnsRecord($zoneId, $recordId);
        } elseif ($zoneId) {
            $existing = $client->findDnsRecord($zoneId, $tunnel->hostname);
            if ($existing !== null) {
                $client->deleteDnsRecord($zoneId, $existing['id']);
            }
        }
    }

    private static function removeFromIngress(CloudflareApi $client, string $accountId, string $tunnelId, string $hostname): void
    {
        $ingress = CloudflareApi::removeHostnameIngress($client->getIngress($accountId, $tunnelId), $hostname);
        $client->putIngress($accountId, $tunnelId, $ingress);
    }

    /**
     * The origin of a domain served through the host proxy, at an address its vhost listens on.
     *
     * @param  Collection<int, ProxyRule>  $rules
     * @return array{string, array<string, mixed>}
     */
    private static function hostProxyIngress(User $user, Domain $domain, Collection $rules): array
    {
        $sslOn = $domain->sslEnabled();
        $rule = $rules->firstWhere('listen_port', $sslOn ? 443 : 80);
        $origin = HostProxyOrigin::url($sslOn, $rule?->listen_ip, $user->getBindIpAddresses());

        $originRequest = ['httpHostHeader' => $domain->domain];
        if ($sslOn) {
            $originRequest['originServerName'] = $domain->domain;
            $originRequest['noTLSVerify'] = true;
        }

        return [$origin, $originRequest];
    }

    /**
     * Push Cloudflare Tunnel ingress from ProxyRule rows for this domain (source of truth).
     * Empty/disabled rules remove each tunnel hostname from ingress (DNS stays).
     */
    public static function syncFromProxyRules(User $user, Domain $domain): void
    {
        $tunnels = Tunnel::forDomain($domain);
        $cloudflare = array_values(array_filter(
            $tunnels,
            static fn (Tunnel $t): bool => $t->isCloudflare()
        ));
        if ($cloudflare === []) {
            return;
        }

        self::assertDinD($user);
        $client = self::clientFor($user);
        $cfTunnel = self::onTunnel(fn (): array => self::ensureTunnel($user));

        $rules = ProxyRule::query()
            ->where('transport', 'http')
            ->where('enabled', true)
            ->where('server_name', $domain->domain)
            ->orderBy('listen_port')
            ->get();

        $ingress = self::onTunnel(fn (): array => $client->getIngress($cfTunnel['account_id'], $cfTunnel['tunnel_id']));

        if ($rules->isEmpty()) {
            foreach ($cloudflare as $tunnel) {
                $ingress = CloudflareApi::removeHostnameIngress($ingress, $tunnel->hostname);
            }
            self::onTunnel(fn () => $client->putIngress($cfTunnel['account_id'], $cfTunnel['tunnel_id'], $ingress));

            return;
        }

        /** @var ProxyRule $rule */
        $rule = $rules->firstWhere('listen_port', 443)
            ?? $rules->firstWhere('listen_port', 80)
            ?? $rules->first();

        $upstreamPort = (int) $rule->upstream_port;
        if ($upstreamPort < 1 || $upstreamPort > 65535) {
            throw new CloudflareException('Upstream port must be 1-65535.');
        }

        $gated = SitePasswordProtection::isEnabled($user) || SiteIpAccess::hasRules($user) || MaintenanceMode::isEnabled($user);
        if ($gated) {
            // Hairpin through host nginx-proxy so the site password, IP rules and maintenance page apply.
            [$origin, $originRequest] = self::hostProxyIngress($user, $domain, $rules);
        } else {
            $origin = CloudflareApi::originServiceUrl($upstreamPort);
            $originRequest = new \stdClass;
        }

        foreach ($cloudflare as $tunnel) {
            $ingress = CloudflareApi::upsertHostnameIngress(
                $ingress,
                $tunnel->hostname,
                $origin,
                $originRequest
            );

            $details = $tunnel->getDetails();
            $zoneId = is_string($details['cloudflare_zone_id'] ?? null) ? $details['cloudflare_zone_id'] : null;
            if ($zoneId === null || $zoneId === '') {
                $zoneId = self::zoneFor($client, $tunnel->hostname)['id'];
            }
            $record = self::onDns(
                fn (): array => $client->ensureDnsCname($zoneId, $tunnel->hostname, $cfTunnel['tunnel_id'])
            );
            $tunnel->setDetails([
                'cloudflare_zone_id' => $zoneId,
                'cloudflare_dns_record_id' => $record['id'],
            ]);
            $tunnel->save();
        }

        self::onTunnel(fn () => $client->putIngress($cfTunnel['account_id'], $cfTunnel['tunnel_id'], $ingress));
    }

    /**
     * @return array{id: string, name: string}
     */
    private static function zoneFor(CloudflareApi $client, string $hostname): array
    {
        return self::needing(self::ZONE_READ, 'zone', fn (): array => $client->findZoneForHostname($hostname));
    }

    private static function onDns(callable $call): mixed
    {
        return self::needing(self::DNS_EDIT, 'zone', $call);
    }

    private static function onTunnel(callable $call): mixed
    {
        return self::needing(self::TUNNEL_EDIT, 'account', $call);
    }

    /**
     * Only an answer from Cloudflare is classified: the engine's own refusals carry no
     * HTTP status and keep their message.
     */
    private static function needing(string $permission, string $resource, callable $call): mixed
    {
        try {
            return $call();
        } catch (ConnectionException $e) {
            throw CloudflareFailure::of($e, $permission, $resource);
        } catch (CloudflareException $e) {
            throw $e->responseStatus() === null ? $e : CloudflareFailure::of($e, $permission, $resource);
        }
    }

    /**
     * Tear down Cloudflare tunnels + connector for a project.
     * PanelAlpha Online rows are removed via domain/account delete
     * ({@see TunnelManager::removeTunnel} → remote DELETE on the license proxy).
     */
    public static function teardownProject(User $user): void
    {
        $token = $user->getCloudflareApiToken();
        $accountId = $user->getCloudflareAccountId();
        $tunnelId = $user->getCloudflareTunnelId();

        $tunnels = Tunnel::query()
            ->where('user_id', $user->id)
            ->where('provider', Tunnel::PROVIDER_CLOUDFLARE)
            ->get();
        foreach ($tunnels as $tunnel) {
            try {
                self::teardownHostname($user, $tunnel);
                $tunnel->delete();
            } catch (\Throwable $e) {
                Log::warning(
                    "Cloudflare tunnel teardown failed for {$tunnel->hostname}: ".$e->getMessage()
                );
                try {
                    $tunnel->delete();
                } catch (\Throwable $ignored) {
                    // best-effort
                }
            }
        }

        if ($token !== null && $accountId !== null && $tunnelId !== null) {
            try {
                $client = new CloudflareApi($token);
                $client->deleteTunnel($accountId, $tunnelId);
            } catch (\Throwable $e) {
                Log::warning(
                    "Cloudflare tunnel teardown failed for {$user->username}: ".$e->getMessage()
                );
            }
        }

        self::clearConnectorState($user);
    }

    /**
     * Clear connector conf (autostart=false) + wipe CF ids from User.details.
     * Does not delete the remote CF tunnel object (caller may have already done that).
     */
    public static function clearConnectorState(User $user): void
    {
        try {
            self::disableConnector($user);
        } catch (\Throwable $e) {
            Log::warning(
                "Could not stop cloudflared for {$user->username}: ".$e->getMessage()
            );
        }

        $details = $user->getDetails();
        unset(
            $details['cloudflare_api_token'],
            $details['cloudflare_tunnel_token'],
            $details['cloudflare_tunnel_id'],
            $details['cloudflare_account_id']
        );
        $user->details = $details;
        $user->save();
    }

    /**
     * @deprecated Legacy file the previous init's cloudflared.sh used; kept for cleanup.
     */
    public static function connectorEnvPath(User $user): string
    {
        return $user->project()->homeDirPath().'/.panelalpha/cloudflared.env';
    }

    public static function removeConnectorToken(User $user): void
    {
        try {
            $path = self::connectorEnvPath($user);
            (new System)->exec(Privileged::accountFiles(...$user->linuxIds())->removeIfExists($path));
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Configure the account's cloudflared: whether it runs, and its token.
     * Takes effect when the account next starts, or now through
     * {@see reloadConnector()}.
     */
    public static function renderConnector(User $user, bool $autostart, ?string $tunnelToken = null): void
    {
        $runtime = $user->project()->runtime();
        if (! ($runtime instanceof Dind)) {
            return;
        }

        $token = $autostart ? (is_string($tunnelToken) ? trim($tunnelToken) : '') : '';
        if ($autostart && $token === '') {
            $token = trim((string) ($user->getCloudflareTunnelToken() ?? ''));
        }
        $enabled = $autostart && $token !== '';

        $runtime->services()->configure(self::CONNECTOR, $enabled, $enabled ? ['TUNNEL_TOKEN' => $token] : []);
    }

    /** Whether this account should be running its connector right now. */
    public static function connectorWanted(User $user): bool
    {
        $token = $user->getCloudflareTunnelToken();

        return $token !== null && trim($token) !== '' && Tunnel::projectHasCloudflareTunnels($user);
    }

    /**
     * Apply the configured connector inside a running DinD account (best-effort).
     */
    public static function reloadConnector(User $user): void
    {
        $runtime = $user->project()->runtime();
        if (! ($runtime instanceof Dind)) {
            return;
        }
        try {
            $runtime->services()->apply(self::CONNECTOR);
        } catch (\Throwable $e) {
            // Container may be down during account create / teardown.
            Log::info("cloudflared reload skipped for {$user->username}: ".$e->getMessage());
        }
    }

    public static function ensureConnectorRunning(User $user): void
    {
        self::assertDinD($user);

        $tunnelToken = $user->getCloudflareTunnelToken();
        if ($tunnelToken === null || trim($tunnelToken) === '') {
            throw new CloudflareException(
                "Project '{$user->username}' has no Cloudflare tunnel token; call ensureTunnel first."
            );
        }

        self::renderConnector($user, true, $tunnelToken);
        self::removeConnectorToken($user);
        self::reloadConnector($user);
    }

    /**
     * Stop cloudflared and clear its token from the account (keep User.details tunnel ids). The legacy token
     * file goes first, so a connector that cannot be rendered still loses it. An account without a project
     * directory has no connector, and writing its conf would create the directory and keep the name held on the
     * host after the project is gone; the create renders the connector itself once it has made the directory.
     */
    public static function disableConnector(User $user): void
    {
        $runtime = $user->project()->runtime();
        if (! ($runtime instanceof Dind)) {
            return;
        }
        self::removeConnectorToken($user);
        if (! $runtime->hasProjectDirectory()) {
            return;
        }
        self::renderConnector($user, false);
        self::reloadConnector($user);
    }

    public static function stopConnector(User $user): void
    {
        self::disableConnector($user);
    }

    public static function assertDinD(User $user): void
    {
        if (! ($user->project()->runtime() instanceof Dind)) {
            throw new CloudflareException(
                "Cloudflare tunnels are only supported for DinD projects ('{$user->username}' is not DinD)."
            );
        }
    }
}
