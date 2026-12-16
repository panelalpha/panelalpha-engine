<?php

namespace App\Integrations\Tunnels;

use App\Exceptions\TunnelHostnameUnavailableException;
use App\Jobs\ExpireTunnel;
use App\Lib\Apis\Cloudflare\CloudflareException;
use App\Lib\Apis\PanelAlpha\PanelAlphaException;
use App\Lib\Domains\DomainAllocator;
use App\Models\Domain;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\Migration\PreviewTunnel;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Shared tunnel entry point: guards + dispatch to Cloudflare or PanelAlpha Online.
 *
 * Provider-specific work lives in {@see Cloudflare} and {@see PanelAlphaConnect}.
 * Controllers and console commands call this class so create/delete/sync rules
 * stay in one place.
 */
class TunnelManager
{
    /** The prefix of the labels the engine allocates for a tunnel it names itself. */
    public const PREVIEW_LABEL_PREFIX = 'preview-';

    /** Random characters in an allocated label, drawn from [a-z0-9]. */
    private const PREVIEW_LABEL_LENGTH = 8;

    /** Labels tried before an allocation gives up and answers `tunnel_hostname_unavailable`. */
    private const PREVIEW_ATTEMPTS = 5;

    /**
     * Held per hostname from the "is it free" check until the row is stored, so parallel creates for one name reach
     * the provider one at a time and the later ones find it taken.
     */
    private const CREATE_LOCK = 'tunnel-create:';

    private const CREATE_LOCK_SECONDS = 60;

    /** Siblings (`api-<name>` and the like) one project may hold; labels are fleet-wide, so this stays small. */
    public const MAX_SIBLING_LABELS = 5;

    /**
     * Everything that must hold before a tunnel is worth attempting, shared by the API and the console command,
     * which fails before its confirmation prompt. Returns the normalised pair.
     *
     * @return array{0: string, 1: string} hostname, provider
     */
    public static function assertCreatable(
        User $user,
        Domain $domain,
        string $hostname,
        string $provider = Tunnel::PROVIDER_CLOUDFLARE
    ): array {
        $hostname = strtolower(trim($hostname));
        $provider = strtolower(trim($provider));

        if ($hostname === '') {
            throw new CloudflareException('Tunnel hostname is required.');
        }
        if (! in_array($provider, Tunnel::PROVIDERS, true)) {
            throw new CloudflareException(
                "Unsupported tunnel provider '{$provider}'. Supported: ".implode(', ', Tunnel::PROVIDERS)
            );
        }
        if ($domain->user_id !== $user->id) {
            throw new CloudflareException('Domain does not belong to this project.');
        }
        // A hostname that is already something else on this engine is a conflict, except a PanelAlpha Online
        // name attached to the project domain of the same name: WithoutDNS forwards with `Host:
        // <target_domain>`, so that is how the application sees the name its visitors typed.
        $attachedToItsOwnName = PanelAlphaConnect::servesItsOwnPublicName(
            (string) $domain->domain,
            $hostname,
            $provider
        );

        if (Tunnel::hostnameExists($hostname)
            || (Domain::domainOrAliasExists($hostname) && ! $attachedToItsOwnName)
        ) {
            // domainOrAliasExists already includes tunnels; keep message clear.
            throw new CloudflareException("Hostname '{$hostname}' is already in use.");
        }

        // Provider-specific preconditions, asked here rather than discovered
        // halfway through creating something: a Cloudflare tunnel needs the
        // project's API token, and a PanelAlpha Online hostname has to be a
        // single label under the zone the proxy serves.
        if ($provider === Tunnel::PROVIDER_CLOUDFLARE) {
            Cloudflare::clientFor($user);
        }
        if ($provider === Tunnel::PROVIDER_PANELALPHA) {
            PanelAlphaConnect::assertPanelAlphaOnlineHostname($hostname);
            PanelAlphaConnect::targetIpv4();
            self::assertProjectsOwnLabel($user, $domain, $hostname);
        }

        return [$hostname, $provider];
    }

    /**
     * Labels are fleet-wide, so a project gets only names built from its own: the project or domain name, a sibling
     * (`api-<name>`), a suffixed one (`<name>-<suffix>`) or an allocated preview label, with a cap on siblings.
     */
    private static function assertProjectsOwnLabel(User $user, Domain $domain, string $hostname): void
    {
        $label = (string) PanelAlphaConnect::pathFromHostname($hostname);
        if (self::isPreviewLabel($label)) {
            return;
        }

        $names = self::projectNames($user, $domain);
        if (in_array($label, $names, true)) {
            return;
        }
        if (! self::isSiblingOf($label, $names)) {
            throw new PanelAlphaException(
                "Hostname '{$hostname}' is not a name of this project. Use ".implode(' or ', array_map(
                    static fn (string $name): string => "{$name}.".PanelAlphaConnect::PARENT_DOMAIN,
                    $names
                )).", a sibling such as api-{$names[0]}.".PanelAlphaConnect::PARENT_DOMAIN
                .', or omit the hostname for an allocated preview name.'
            );
        }

        $siblings = Tunnel::query()
            ->where('user_id', $user->id)
            ->where('provider', Tunnel::PROVIDER_PANELALPHA)
            ->with('domain')
            ->get()
            ->filter(static function (Tunnel $tunnel) use ($user): bool {
                $own = (string) PanelAlphaConnect::pathFromHostname((string) $tunnel->hostname);
                $domain = $tunnel->domain;

                return ! self::isPreviewLabel($own)
                    && ! in_array($own, $domain instanceof Domain ? self::projectNames($user, $domain) : [], true);
            })
            ->count();
        if ($siblings >= self::MAX_SIBLING_LABELS) {
            throw new PanelAlphaException(
                'This project already has '.self::MAX_SIBLING_LABELS.' sibling *.'.PanelAlphaConnect::PARENT_DOMAIN
                .' names. Delete one before adding another.'
            );
        }
    }

    /**
     * Over the API a hostname must be the domain's own label or a sibling ending in `-<label>`: labels are first come,
     * first served. A hostname that is not one label is left to the provider check.
     *
     * @throws ValidationException
     */
    public static function refuseForeignLabel(Domain $domain, string $hostname, string $provider): void
    {
        if ($hostname === '' || strtolower(trim($provider)) !== Tunnel::PROVIDER_PANELALPHA) {
            return;
        }
        $label = PanelAlphaConnect::pathFromHostname($hostname);
        if ($label === null) {
            return;
        }
        $name = strtolower((string) $domain->domain);
        $own = PanelAlphaConnect::pathFromHostname($name) ?? PreviewTunnel::label($name);
        if ($own === '' || $label === $own || (strlen($label) > strlen($own) + 1 && str_ends_with($label, '-'.$own))) {
            return;
        }

        $parent = PanelAlphaConnect::PARENT_DOMAIN;
        throw ValidationException::withMessages([
            'hostname' => "{$label}.{$parent} is not a name of {$domain->domain}: use {$own}.{$parent} or a sibling of it "
                ."such as api-{$own}.{$parent}, or omit hostname to get a preview name.",
        ]);
    }

    private static function isPreviewLabel(string $label): bool
    {
        return preg_match('/^'.self::PREVIEW_LABEL_PREFIX.'[a-z0-9]{'.self::PREVIEW_LABEL_LENGTH.'}$/', $label) === 1;
    }

    /** @param  list<string>  $names */
    private static function isSiblingOf(string $label, array $names): bool
    {
        foreach ($names as $name) {
            if (str_ends_with($label, '-'.$name) || str_starts_with($label, $name.'-')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The domain's own label (`shop` for shop.panelalpha.online, `shop-example-com` for shop.example.com) and the
     * project's username.
     *
     * @return non-empty-list<string>
     */
    private static function projectNames(User $user, Domain $domain): array
    {
        $domainName = strtolower(rtrim(trim((string) $domain->domain), '.'));
        $names = [
            PanelAlphaConnect::pathFromHostname($domainName) ?? trim((string) preg_replace('/[^a-z0-9]+/', '-', $domainName), '-'),
            trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $user->username)), '-'),
        ];

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    public static function createTunnel(
        User $user,
        Domain $domain,
        string $hostname,
        string $provider = Tunnel::PROVIDER_CLOUDFLARE,
        string $purpose = Tunnel::PURPOSE_DEFAULT,
        ?CarbonInterface $expiresAt = null
    ): Tunnel {
        $lock = Cache::lock(self::CREATE_LOCK.strtolower(trim($hostname)), self::CREATE_LOCK_SECONDS);

        $tunnel = $lock->block(self::CREATE_LOCK_SECONDS, function () use ($user, $domain, $hostname, $provider, $purpose): Tunnel {
            [$hostname, $provider] = self::assertCreatable($user, $domain, $hostname, $provider);

            return self::createWithProvider($user, $domain, $hostname, $provider, $purpose === Tunnel::PURPOSE_PREVIEW);
        });
        self::recordLifetime($tunnel, $purpose, $expiresAt);
        self::scheduleExpiry($tunnel, $expiresAt);

        return $tunnel;
    }

    /**
     * Allocate a free `preview-<8>` label under panelalpha.online and create the tunnel. A collision, local or
     * at the proxy, is retried with a new draw; only when every attempt is taken does the caller get
     * `tunnel_hostname_unavailable`.
     */
    public static function createAllocatedTunnel(
        User $user,
        Domain $domain,
        string $purpose = Tunnel::PURPOSE_DEFAULT,
        ?CarbonInterface $expiresAt = null
    ): Tunnel {
        for ($attempt = 0; $attempt < self::PREVIEW_ATTEMPTS; $attempt++) {
            $hostname = self::previewHostname();

            try {
                return self::createTunnel(
                    $user,
                    $domain,
                    $hostname,
                    Tunnel::PROVIDER_PANELALPHA,
                    $purpose,
                    $expiresAt
                );
            } catch (CloudflareException|PanelAlphaException $e) {
                if (! DomainAllocator::nameIsTaken($e)) {
                    throw $e;
                }
            }
        }

        throw new TunnelHostnameUnavailableException(self::PREVIEW_ATTEMPTS);
    }

    /** A random `preview-<8 [a-z0-9]>.panelalpha.online` name. */
    public static function previewHostname(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $label = self::PREVIEW_LABEL_PREFIX;
        for ($i = 0; $i < self::PREVIEW_LABEL_LENGTH; $i++) {
            $label .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $label.'.'.PanelAlphaConnect::PARENT_DOMAIN;
    }

    private static function createWithProvider(
        User $user,
        Domain $domain,
        string $hostname,
        string $provider,
        bool $preview
    ): Tunnel {
        if ($provider === Tunnel::PROVIDER_CLOUDFLARE) {
            return Cloudflare::createHostname($user, $domain, $hostname);
        }

        if ($provider === Tunnel::PROVIDER_PANELALPHA) {
            $tunnel = PanelAlphaConnect::createTunnel($user, $domain, $hostname, forwardDomain: $preview);
            self::rebuildForSibling($domain, $tunnel);

            return $tunnel;
        }

        throw new CloudflareException("Unsupported tunnel provider '{$provider}'.");
    }

    /**
     * Write the engine's own lifetime and intent. The proxy's `valid_until` --
     * the expiry Connect put on its site -- is a different value and is left as
     * the provider wrote it; only `expires_at` drives expiry here.
     */
    private static function recordLifetime(Tunnel $tunnel, string $purpose, ?CarbonInterface $expiresAt): void
    {
        $tunnel->setDetails(array_filter([
            'purpose' => $purpose,
            'expires_at' => $expiresAt?->toIso8601String(),
        ], static fn (?string $value): bool => $value !== null));
        $tunnel->save();
    }

    /**
     * The pass that removes the tunnel at the lifetime it was given, instead of
     * at the next sweep; the sweep stays as the fallback for a lost job.
     */
    private static function scheduleExpiry(Tunnel $tunnel, ?CarbonInterface $expiresAt): void
    {
        if ($expiresAt === null) {
            return;
        }

        dispatch((new ExpireTunnel($tunnel->id))->delay($expiresAt));
    }

    /**
     * Remove a public tunnel hostname: the remote registration (best-effort),
     * the local row, and the domain's vhost aliases.
     */
    public static function removeTunnel(User $user, Tunnel $tunnel): void
    {
        $domain = $tunnel->domain;
        self::forgetTunnel($user, $tunnel);

        if ($domain instanceof Domain) {
            self::rebuildForSibling($domain, $tunnel);
        }
    }

    /** Drop the registration and the row, leaving the domain's aliases alone. */
    private static function forgetTunnel(User $user, Tunnel $tunnel): void
    {
        if ((int) $tunnel->user_id !== (int) $user->id) {
            throw new CloudflareException('Tunnel does not belong to this project.');
        }

        $wasCloudflare = $tunnel->isCloudflare();

        if ($wasCloudflare) {
            Cloudflare::teardownHostname($user, $tunnel);
        } elseif ($tunnel->isPanelAlpha()) {
            PanelAlphaConnect::deleteTunnelRemote($tunnel);
        }

        $tunnel->delete();

        if ($wasCloudflare && ! Tunnel::projectHasCloudflareTunnels($user)) {
            Cloudflare::disableConnector($user);
        }
    }

    /**
     * A panelalpha.online name beside the domain (`api-<name>`) is forwarded
     * with its own Host, so the domain's site starts or stops answering to it.
     */
    private static function rebuildForSibling(Domain $domain, Tunnel $tunnel): void
    {
        if (! $tunnel->isPanelAlpha()
            || PanelAlphaConnect::servesItsOwnPublicName((string) $domain->domain, (string) $tunnel->hostname, Tunnel::PROVIDER_PANELALPHA)
        ) {
            return;
        }
        $domain->projectDomain()->rebuild();
        (new System)->reloadWebserver();
    }

    public static function teardownDomain(User $user, Domain $domain): void
    {
        foreach (Tunnel::forDomain($domain) as $tunnel) {
            try {
                // The domain is going away: nothing to rebuild.
                self::forgetTunnel($user, $tunnel);
            } catch (\Throwable $e) {
                Log::warning(
                    "Tunnel teardown failed for {$tunnel->hostname}: ".$e->getMessage()
                );
                try {
                    $tunnel->delete();
                } catch (\Throwable $ignored) {
                    // best-effort
                }
            }
        }
    }

    /**
     * After ProxyRule changes: push upstream into provider-specific tunnel config.
     * Cloudflare: ingress + DNS. PanelAlpha Online: no-op (Connect does not track upstream port).
     */
    public static function syncFromProxyRules(User $user, Domain $domain): void
    {
        Cloudflare::syncFromProxyRules($user, $domain);
    }
}
