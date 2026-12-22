<?php

namespace App\Lib\Domains;

use App\Exceptions\DeployBusyException;
use App\Exceptions\DockerErrorException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Exceptions\WebserverConfigRejectedException;
use App\Integrations\Tunnels\PanelAlphaConnect;
use App\Integrations\Tunnels\TunnelManager;
use App\Lib\Limits\CreateLock;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Lib\Ssl\KeptCertificate;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Task;
use App\Models\Tunnel;
use App\Models\User;
use App\Rules\DomainName;
use App\System;
use App\System\Project\Dind\Networking;
use App\System\Project\Domain as ProjectDomain;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use App\System\Projects;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moving a project's main domain to a new name, as `PUT /projects/{project}` with `domain` does it: a new domain row
 * carrying the old one's settings and aliases, the proxy rules retargeted, then the old one removed.
 */
final class MainDomainRename
{
    /** How long a rename's lock lives if its holder dies; longer than a rename on a host with many (Open)LiteSpeed sites. */
    public const int LOCK_SECONDS = 900;

    private const PROXY_ZONE_REFUSAL = 'Names under '.DomainPlan::PANELALPHA_ONLINE.' are registered with PanelAlpha Online '
        .'and served through its proxy, so a main domain is not renamed to one. Add the name as a tunnel instead.';

    /**
     * Point the project's main domain at $newFqdn; the caller saves the user. A name given as `www.example.org` is the
     * name under it, as adding a domain makes it, and the same name in any case is left alone, so its vhost is not torn
     * down and rebuilt for nothing. It holds the project's {@see DomainSetLock}, as a domain update, delete or PHP
     * version change does: one that loaded the old row would otherwise write its vhost back after the rename removed it.
     *
     * @throws ProblemException domain_taken, when another project took the name since it was validated; 409
     *                          domain_change_running while another change of the project's domains outlasts the wait
     * @throws ProjectBusyException while another rename of the project's main domain runs, or the project is being deleted
     */
    public static function apply(User $user, string $newFqdn): void
    {
        // One rename of a project at a time: the claim only guards `users.domain`, so two renames could both move the
        // same old row and leave two `main` rows.
        $lock = Cache::lock(self::lockKey($user), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw ProjectBusyException::mainDomainRenaming((string) $user->username);
        }

        try {
            ProjectDeleter::assertNotDeleting($user);
            DomainSetLock::hold($user, static fn () => self::applyLocked($user, $newFqdn), self::LOCK_SECONDS);
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see apply()}, saved, then a redeploy of a container project whose public URL moved, so the running app starts
     * with the address its env overrides now carry. A deploy that renames as it routes needs none: it starts the app
     * itself. Refused before anything changes while a backup or restore runs and, for a container project, while a
     * deploy does: that one may have told the app its old address already, and the redeploy could not start beside it.
     *
     * @return ?Task the redeploy
     *
     * @throws DeployBusyException while a deploy of the container project is queued or running
     * @throws ProjectBusyException while a backup, restore, copy or push of it is
     */
    public static function applyAndRedeploy(User $user, string $newFqdn): ?Task
    {
        $rebuild = app(ProjectRebuild::class);
        $change = static fn (): ?Task => self::moveAndQueue($rebuild, $user, $newFqdn);

        return Projects::isDind($user) ? $rebuild->whileIdle($user, $change) : $rebuild->whileNoBackup($user, $change);
    }

    private static function moveAndQueue(ProjectRebuild $rebuild, User $user, string $newFqdn): ?Task
    {
        $publicUrlBefore = Networking::publicUrlOf($user);
        self::apply($user, $newFqdn);
        $user->save();
        if ($user->getAppPort() === null || Networking::publicUrlOf($user) === $publicUrlBefore) {
            return null;
        }

        return $rebuild->queue($user, ProjectRebuild::REBUILD, null, null, null);
    }

    /**
     * For a delete, which holds the project's deploy lock by now: a rename that starts after this check sees that lock.
     *
     * @throws ProjectBusyException while a rename of the project's main domain runs
     */
    public static function assertNotRunning(User $user): void
    {
        $lock = Cache::lock(self::lockKey($user), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw ProjectBusyException::mainDomainRenaming((string) $user->username);
        }
        $lock->release();
    }

    public static function lockKey(User $user): string
    {
        return "main-domain-rename:{$user->id}";
    }

    private static function applyLocked(User $user, string $newFqdn): void
    {
        $oldFqdn = self::currentName($user, $user->getMainDomain());
        $requested = trim($newFqdn);

        if (self::isSameName($oldFqdn, $requested)) {
            return;
        }

        [$newFqdn] = self::nameFor($requested);
        if (self::isSameName($oldFqdn, $newFqdn)) {
            return;
        }

        $domain = $user->getMainDomain() ?? self::placeholder($user);
        $newDomain = self::replacement($domain, $requested);

        $previous = $user->getOriginal('domain');
        $oldPublicUrl = Networking::publicUrlOf($user);
        $routing = self::routingOf($user, $oldFqdn);
        self::claimNameUnderNamesLock($user, $requested, $newFqdn);

        try {
            self::moveDomain($user, $domain, $newDomain, $routing, $oldFqdn, $newFqdn);
        } catch (\Throwable $e) {
            self::writeNameBack($user, $previous, $newFqdn);

            throw self::renameFailed($newFqdn, $e);
        }
        $user->domain = $newFqdn;
        $user->syncOriginalAttribute('domain');

        $user->setDetails(['domain' => self::allocationFor($newFqdn)]);
        if ($oldFqdn !== '') {
            KeptCertificate::keep($user, $oldFqdn);
        }
        PhpErrorLogConfig::followDomains($user);
        PublicUrlOverrides::follow($user, $oldPublicUrl, Networking::publicUrlOf($user));
    }

    /**
     * The name checked again and claimed under the engine-wide names lock a domain create and an alias change take:
     * one of them sent with this rename could otherwise pass its check before either write landed, and two projects
     * would serve one name.
     *
     * @throws ProblemException domain_taken
     */
    private static function claimNameUnderNamesLock(User $user, string $requested, string $newFqdn): void
    {
        $wait = (int) config('limits.create_lock_wait_seconds', CreateLock::WAIT_SECONDS);
        try {
            NewDomain::holdNames($wait, static function () use ($user, $requested, $newFqdn): void {
                if (($taken = self::takenName($user, $requested)) !== null) {
                    throw ProblemException::one('domain', 'domain_taken', "{$taken} is already on this engine.");
                }
                self::claimName($user, $newFqdn);
            });
        } catch (LockTimeoutException) {
            throw ProblemException::conflict('domain', 'create_in_progress', 'Another domain is being added on this server; try again.');
        }
    }

    /**
     * Retargets the proxy rules before the new vhost is rendered: DinD routing is driven only by
     * ProxyRule rows (no app_port fallback), and Domain::delete() would drop rules keyed by the old name.
     */
    private static function retargetRouting(User $user, string $oldFqdn, string $newFqdn): void
    {
        $retargeted = $oldFqdn === '' ? 0 : ProxyRule::retargetServerName($user->username, $oldFqdn, $newFqdn);
        if ($retargeted === 0) {
            self::generateDindRouting($user, $newFqdn);
        }
    }

    /**
     * A vhost is rendered from the rules named after it, so a failure puts the routing back
     * before the old vhost is rendered again.
     *
     * The host is rendered once, after the row swap ({@see republishOnHost()}): (Open)LiteSpeed rewrite every site
     * and restart on each render, which costs minutes on a host with many sites.
     *
     * @param  list<array<string, mixed>>  $routing
     */
    private static function moveDomain(User $user, Domain $domain, Domain $newDomain, array $routing, string $oldFqdn, string $newFqdn): void
    {
        $oldNameTunnels = self::oldNameTunnels($domain, $oldFqdn);
        $expiredTunnels = self::expiredTunnels($domain, $oldFqdn);
        $newVhost = self::projectVhost($newDomain);
        try {
            self::retargetRouting($user, $oldFqdn, $newFqdn);
            $newVhost->create(renderOnHost: false);
        } catch (\Throwable $e) {
            self::restoreRouting($user, $routing, $oldFqdn, $newFqdn);
            throw $e;
        }

        $oldVhost = self::projectVhost($domain);
        try {
            self::deleteVhostIgnoringFailure($oldVhost);
            self::replaceDomainRow($domain, $newDomain);
        } catch (\Throwable $e) {
            self::restoreRouting($user, $routing, $oldFqdn, $newFqdn);
            self::restoreVhosts($oldVhost, $newVhost);
            throw $e;
        }
        self::republishOnHost($newVhost, $newFqdn);
        self::releaseTunnels($oldNameTunnels);
        self::expireTunnels($user, $expiredTunnels);
    }

    /**
     * The rename's one host render, with the old row gone and the new one saved: (Open)LiteSpeed render every site from
     * the saved rows, so the new name is on its listener and the old name is pruned here. The rename itself is done, so
     * a failure is reported and left to `pae project:domain:rebuild` rather than undoing it.
     */
    private static function republishOnHost(ProjectDomain $vhost, string $newFqdn): void
    {
        try {
            $vhost->republishOnHost();
        } catch (\Throwable $e) {
            Log::error(
                'Rendering a renamed domain on the webserver failed; `pae project:domain:rebuild` puts it back.',
                ['domain' => $newFqdn, 'error' => $e->getMessage()],
            );
        }
    }

    private static function projectVhost(Domain $domain): ProjectDomain
    {
        return $domain->getUser()->project(app(System::class))->domain($domain);
    }

    /**
     * One transaction, so a failed insert cannot leave the old row already deleted. Any other `main` row of the project,
     * left by an earlier race of two renames, becomes an addon, as a switch does it ({@see MainDomainSwitch}), so it can
     * be deleted again.
     */
    private static function replaceDomainRow(Domain $domain, Domain $newDomain): void
    {
        DB::transaction(static function () use ($domain, $newDomain): void {
            $domain->delete();
            $newDomain->save();
            $stale = Domain::query()
                ->where('user_id', $newDomain->user_id)
                ->where('type', 'main')
                ->whereKeyNot($newDomain->getKey())
                ->get();
            foreach ($stale as $old) {
                /** @var Domain $old */
                $old->type = 'addon';
                $old->save();
            }
        });
    }

    /** The old vhost is gone and the new one is up; put them back the other way round. */
    private static function restoreVhosts(ProjectDomain $oldVhost, ProjectDomain $newVhost): void
    {
        try {
            $oldVhost->rebuild();
        } catch (\Throwable $e) {
            Log::error("Rebuilding the vhost of {$oldVhost->model()->domain} after a failed rename failed: ".$e->getMessage());
        }

        try {
            $newVhost->delete();
        } catch (\Throwable $e) {
            Log::error("Removing the vhost of {$newVhost->model()->domain} after a failed rename failed: ".$e->getMessage());
        }
    }

    private static function generateDindRouting(User $user, string $newFqdn): void
    {
        $appPort = $user->getTemplate() === 'dind' ? $user->getAppPort() : null;
        if ($appPort !== null) {
            ProxyRule::ensureGeneratedHttpPair($user->username, $newFqdn, $appPort, $user->getAppPortScheme());
        }
    }

    /** The renamed-away name keeps its certificate for a re-add moments later ({@see KeptCertificate}). */
    private static function deleteVhostIgnoringFailure(ProjectDomain $vhost): void
    {
        try {
            $vhost->delete(keepCertificate: true, renderOnHost: false);
        } catch (\Throwable $e) {
            Log::warning("Could not delete the old vhost of {$vhost->model()->domain} during a rename: ".$e->getMessage());
        }
    }

    /**
     * The reason a failed rename answers with, so the caller is not left with a bare 500.
     * The cause is reported first: a validation answer never reaches the log. A webserver's own output names container
     * paths and other sites' files, so a refused configuration stays in the log.
     */
    private static function renameFailed(string $newFqdn, \Throwable $cause): ProblemException
    {
        if ($cause instanceof ProblemException) {
            return $cause;
        }
        report($cause);

        $refused = $cause instanceof WebserverConfigRejectedException
            || ($cause instanceof DockerErrorException && ! $cause->isContainerUnavailable());
        $reason = $refused
            ? 'the webserver refused the configuration, and the project keeps its old name. What it said is in the engine log.'
            : $cause->getMessage();

        return ProblemException::one(
            'domain',
            'domain_rename_failed',
            "Renaming the main domain to {$newFqdn} failed: {$reason}"
        );
    }

    /**
     * Claims the name before any proxy rule or vhost is touched, so a name another project
     * took since validation is refused by the unique index before anything was rewritten, and a
     * rename or switch that got there first refuses this one.
     *
     * @throws ProblemException domain_taken
     * @throws ProjectBusyException when another request changed the main domain since $user was read
     */
    private static function claimName(User $user, string $newFqdn): void
    {
        // The project is already under $newFqdn while its main domain row is not: a rename to the same name is still
        // moving the row, and going on would save a second main row for one name.
        if (strcasecmp((string) $user->getOriginal('domain'), $newFqdn) === 0) {
            throw ProjectBusyException::mainDomainChanged((string) $user->username);
        }

        try {
            MainDomainClaim::take($user, $newFqdn);
        } catch (UniqueConstraintViolationException) {
            throw ProblemException::one('domain', 'domain_taken', "{$newFqdn} is already on this engine.");
        }
    }

    /**
     * The raw attributes of the old name's proxy rules, read before anything changes so a failed
     * rename can put them back: a failing create() of the new domain deletes the rules moved to it.
     *
     * @return list<array<string, mixed>>
     */
    private static function routingOf(User $user, string $oldFqdn): array
    {
        if ($oldFqdn === '') {
            return [];
        }

        return ProxyRule::forUser($user->username)
            ->whereIn('server_name', [$oldFqdn, 'www.'.$oldFqdn])
            ->get()
            ->map(static fn (ProxyRule $rule): array => $rule->getAttributes())
            ->all();
    }

    /**
     * Raw attributes go back raw: create() would re-encode the already-encoded metadata JSON.
     * A failure is logged, never thrown, so it does not replace the error that failed the rename.
     *
     * @param  list<array<string, mixed>>  $routing
     */
    private static function restoreRouting(User $user, array $routing, string $oldFqdn, string $newFqdn): void
    {
        try {
            if ($oldFqdn !== '' && strcasecmp($oldFqdn, $newFqdn) !== 0) {
                ProxyRule::forUser($user->username)
                    ->whereIn('server_name', [$newFqdn, 'www.'.$newFqdn])
                    ->delete();
                foreach ($routing as $attributes) {
                    unset($attributes['id']);
                    ProxyRule::query()->insert($attributes);
                }
            }
        } catch (\Throwable $restore) {
            Log::error(
                "Restoring proxy rules after a failed rename of {$oldFqdn} to {$newFqdn} failed: ".$restore->getMessage()
            );
        }
    }

    /** A failed write-back is logged, without replacing the error that made the rename fail. */
    private static function writeNameBack(User $user, mixed $previous, string $newFqdn): void
    {
        try {
            User::query()->whereKey($user->getKey())->update(['domain' => $previous]);
        } catch (\Throwable $writeBack) {
            Log::error(
                "Writing the domain {$previous} back after a failed rename to {$newFqdn} failed: ".$writeBack->getMessage()
            );
        }
    }

    /**
     * The `details.domain` block a rename to $newFqdn leaves behind: what the
     * allocator records for a name the caller chose, replacing the old name's.
     *
     * @return array<string, mixed>
     */
    public static function allocationFor(string $newFqdn): array
    {
        return (new AllocatedDomain(
            domain: $newFqdn,
            source: DomainPlan::SOURCE_REQUESTED,
            publiclyResolvable: null,
            tlsTerminatedAt: 'engine',
        ))->toDetails();
    }

    /**
     * Why the main domain cannot be renamed to $newFqdn, or null when it can. The new name is held to the zone rule an
     * addon is ({@see NewDomain::zoneProblem()}): an accepted rename into another project's zone could not be undone,
     * since the old generated name is then refused as a proxy-zone name.
     *
     * @return ?array{code: string, message: string}
     */
    public static function refusal(User $user, string $newFqdn): ?array
    {
        $domain = $user->getMainDomain();
        $oldFqdn = self::currentName($user, $domain);
        $requested = trim($newFqdn);
        if (self::isSameName($oldFqdn, $requested)) {
            return null;
        }
        [$newFqdn] = self::nameFor($requested);
        if (self::isSameName($oldFqdn, $newFqdn)) {
            return null;
        }
        if (str_starts_with(strtolower($newFqdn), 'www.')) {
            return ['code' => 'invalid_domain', 'message' => "{$requested} still starts with www. once its www. is taken off: send the name without it."];
        }
        if (! DomainName::isAliasName($newFqdn)) {
            return ['code' => 'invalid_domain', 'message' => "{$requested} leaves {$newFqdn} once its www. is taken off, which is not a domain name of at least two labels."];
        }
        if (($loop = self::redirectLoop($domain, $requested, $newFqdn)) !== null) {
            return $loop;
        }
        $claim = HostDomain::claimRefusal((string) $user->username, $newFqdn);
        if ($claim !== null) {
            return $claim;
        }
        if (($taken = self::takenName($user, $requested)) !== null) {
            return ['code' => 'domain_taken', 'message' => "{$taken} is already on this engine."];
        }
        if (DomainPlan::inOnlineZone($newFqdn)) {
            return ['code' => 'domain_proxy_zone', 'message' => self::PROXY_ZONE_REFUSAL];
        }
        $zone = NewDomain::zoneProblem($user, $newFqdn, []);
        if ($zone !== null) {
            return ['code' => $zone['code'], 'message' => $zone['message']];
        }

        return self::tunnelRefusal($domain, $oldFqdn);
    }

    /**
     * The renamed row keeps the old one's redirect, so a redirect to the new name or one of the names the row keeps
     * would send every request back to itself.
     *
     * @return ?array{code: string, message: string}
     */
    private static function redirectLoop(?Domain $domain, string $requested, string $newFqdn): ?array
    {
        $url = $domain?->redirectEnabled() ? $domain->getRedirectUrl() : null;
        $target = $url === null ? null : RedirectTarget::host($url);
        if ($domain === null || $target === null) {
            return null;
        }
        $kept = array_filter($domain->getAliases(), static fn (mixed $alias): bool => $alias != 'www.'.$domain->domain);
        $names = [$newFqdn, ...(self::bringsWwwAlias($domain, $requested, $newFqdn) ? ['www.'.$newFqdn] : []), ...$kept];
        if (! in_array($target, array_map(static fn (mixed $name): string => strtolower((string) $name), $names), true)) {
            return null;
        }

        return [
            'code' => 'redirect_loop',
            'message' => "{$domain->domain} redirects to {$target}: under that name every request would be redirected to "
                .'itself again. Change or turn off the redirect first.',
        ];
    }

    /**
     * Tunnels other than the one serving the old name forward to the domain under its current name;
     * the rename would drop them while the provider kept them, so they are deleted first.
     *
     * @return ?array{code: string, message: string}
     */
    private static function tunnelRefusal(?Domain $domain, string $oldFqdn): ?array
    {
        $forwarding = array_map(static fn (Tunnel $tunnel): string => $tunnel->hostname, self::forwardingTunnels($domain, $oldFqdn));
        if ($forwarding === []) {
            return null;
        }

        return [
            'code' => 'domain_has_tunnels',
            'message' => "{$oldFqdn} has tunnels that forward to it (".implode(', ', $forwarding).'); delete them before renaming it.',
        ];
    }

    /**
     * The domain's PanelAlpha Online tunnel that is its old name itself.
     *
     * @return list<Tunnel>
     */
    private static function oldNameTunnels(?Domain $domain, string $oldFqdn): array
    {
        return array_values(array_filter(self::tunnelsOf($domain), static fn (Tunnel $tunnel): bool => self::isOldName($tunnel, $oldFqdn)));
    }

    /**
     * The tunnels that still forward to the domain: one past its lifetime forwards nothing and is not listed either.
     *
     * @return list<Tunnel>
     */
    private static function forwardingTunnels(?Domain $domain, string $oldFqdn): array
    {
        return array_values(array_filter(
            self::tunnelsOf($domain),
            static fn (Tunnel $tunnel): bool => ! self::isOldName($tunnel, $oldFqdn) && ! $tunnel->isExpired(),
        ));
    }

    /** @return list<Tunnel> */
    private static function expiredTunnels(?Domain $domain, string $oldFqdn): array
    {
        return array_values(array_filter(
            self::tunnelsOf($domain),
            static fn (Tunnel $tunnel): bool => ! self::isOldName($tunnel, $oldFqdn) && $tunnel->isExpired(),
        ));
    }

    /** @return list<Tunnel> */
    private static function tunnelsOf(?Domain $domain): array
    {
        return $domain !== null && $domain->exists ? Tunnel::forDomain($domain) : [];
    }

    private static function isOldName(Tunnel $tunnel, string $oldFqdn): bool
    {
        return PanelAlphaConnect::servesItsOwnPublicName($oldFqdn, $tunnel->hostname, $tunnel->provider);
    }

    /**
     * The old name is no longer served here, so its PanelAlpha Online site is deleted
     * rather than left registered for a name this engine forgot.
     *
     * @param  list<Tunnel>  $tunnels
     */
    private static function releaseTunnels(array $tunnels): void
    {
        foreach ($tunnels as $tunnel) {
            self::deleteSiteIgnoringFailure($tunnel);
            $tunnel->delete();
        }
    }

    /**
     * Removed as the expiry job would have removed them, before it got to them; the rename has gone through, so a
     * provider that refuses is logged and the row goes anyway.
     *
     * @param  list<Tunnel>  $tunnels
     */
    private static function expireTunnels(User $user, array $tunnels): void
    {
        foreach ($tunnels as $tunnel) {
            try {
                TunnelManager::removeTunnel($user, $tunnel);
            } catch (\Throwable $e) {
                Log::warning("Could not remove the expired tunnel {$tunnel->hostname} after a rename: ".$e->getMessage());
                $tunnel->delete();
            }
        }
    }

    /** The rename has gone through by now, so a proxy that cannot be reached is logged rather than undoing it. */
    private static function deleteSiteIgnoringFailure(Tunnel $tunnel): void
    {
        try {
            PanelAlphaConnect::deleteTunnelRemote($tunnel);
        } catch (\Throwable $e) {
            Log::warning("Could not delete the PanelAlpha Online site {$tunnel->hostname} after a rename: ".$e->getMessage());
        }
    }

    /**
     * The first name a rename to $newFqdn would take that is already on this engine (the name, then its `www.` alias), or
     * null. The main row's own names and tunnels move with it; other domains count, as two rows for one name share a vhost.
     */
    public static function takenName(User $user, string $newFqdn): ?string
    {
        $domain = $user->getMainDomain();
        $oldFqdn = self::currentName($user, $domain);
        $requested = trim($newFqdn);

        if (self::isSameName($oldFqdn, $requested)) {
            return null;
        }
        [$newFqdn] = self::nameFor($requested);
        if (self::isSameName($oldFqdn, $newFqdn)) {
            return null;
        }
        if (self::heldElsewhere($user, $domain, $newFqdn)) {
            return $newFqdn;
        }

        $www = 'www.'.$newFqdn;
        if (self::bringsWwwAlias($domain, $requested, $newFqdn) && self::heldElsewhere($user, $domain, $www)) {
            return $www;
        }

        return null;
    }

    /**
     * The main name a rename to $fqdn gives the project, with the `www.` alias it brings: `www.example.org` is
     * `example.org`, `www.example.org` kept as an alias, the shape adding a domain creates.
     *
     * @return array{0: string, 1: array<mixed>}
     */
    private static function nameFor(string $fqdn): array
    {
        return NewDomain::withoutWww(trim($fqdn), []);
    }

    /** Whether the renamed row takes `www.<new name>`: the old main's own `www.` alias moves there, or the name was given with it. */
    private static function bringsWwwAlias(?Domain $domain, string $requested, string $newFqdn): bool
    {
        return $requested !== $newFqdn
            || ($domain !== null && in_array('www.'.$domain->domain, $domain->getAliases()));
    }

    private static function currentName(User $user, ?Domain $mainDomain): string
    {
        return trim((string) ($mainDomain?->domain ?? $user->domain ?? ''));
    }

    /** The same name in any case: renaming to it would rebuild the vhost for nothing. */
    private static function isSameName(string $oldFqdn, string $newFqdn): bool
    {
        return $oldFqdn !== '' && strcasecmp($oldFqdn, $newFqdn) === 0;
    }

    /**
     * Another project's `users.domain`, any domain row but $own (by name or
     * alias), or a tunnel not attached to $own.
     */
    private static function heldElsewhere(User $user, ?Domain $own, string $name): bool
    {
        $rows = Domain::query()->where(static function (Builder $query) use ($name): void {
            $query->where('domain', $name)->orWhereJsonContains('details->aliases', $name);
        });
        $tunnels = Tunnel::query()->where('hostname', strtolower($name));
        if ($own !== null && $own->exists) {
            $rows->whereKeyNot($own->getKey());
            $tunnels->where('domain_id', '!=', $own->getKey());
        }

        return User::query()->where('domain', $name)->whereKeyNot($user->getKey())->exists()
            || $rows->exists()
            || $tunnels->exists();
    }

    /**
     * The main domain under its new name: the old one's settings, with its
     * `www.` alias following the name and every other alias kept. A `www.` name is the
     * name under it, with the `www.` one kept as an alias. A rename to one of the row's own aliases makes it the name,
     * so it is no longer an alias of itself.
     */
    public static function replacement(Domain $domain, string $newFqdn): Domain
    {
        [$newFqdn, $ownAliases] = self::nameFor($newFqdn);
        $newDomain = $domain->replicate();
        $newDomain->domain = $newFqdn;
        $newDomain->removeAliases();
        foreach ($domain->getAliases() as $alias) {
            self::carryAlias($domain, $newDomain, $alias, 'www.'.$newFqdn);
        }
        foreach ($ownAliases as $alias) {
            self::carryName($domain, $newDomain, (string) $alias);
        }
        $aliases = array_filter($newDomain->getAliases(), static fn (mixed $alias): bool => strcasecmp((string) $alias, $newFqdn) !== 0);
        $newDomain->setDetails(['aliases' => array_values(array_unique($aliases))]);

        return $newDomain;
    }

    /** Moves one alias onto the renamed row, the old `www.` alias becoming $newWww. */
    private static function carryAlias(Domain $domain, Domain $newDomain, mixed $alias, string $newWww): void
    {
        self::carryName($domain, $newDomain, $alias == 'www.'.$domain->domain ? $newWww : (string) $alias);
    }

    /**
     * An alias the renamed row takes. It is set directly, not with addAlias(), when the row being
     * replaced still holds it: the availability check would find it taken.
     */
    private static function carryName(Domain $domain, Domain $newDomain, string $alias): void
    {
        if (! self::servedBy($domain, $alias)) {
            $newDomain->addAlias($alias);

            return;
        }
        $newDomain->setDetails(['aliases' => [...$newDomain->getAliases(), $alias]]);
    }

    /** The row already serves $name, as its own name, an alias or a tunnel: it goes with the row. */
    private static function servedBy(Domain $domain, string $name): bool
    {
        return strcasecmp((string) $domain->domain, $name) === 0
            || in_array($name, $domain->getAliases())
            || ($domain->exists && $domain->tunnels()->getQuery()->where('hostname', strtolower($name))->exists());
    }

    /** A project with no main domain row gets one, unsaved, to rename from. */
    private static function placeholder(User $user): Domain
    {
        /** @var Domain */
        return Domain::make([
            'user_id' => $user->id,
            'domain' => $user->domain,
            'type' => 'main',
            'details' => [
                'document_root' => "/{$user->domain}/public_html",
                'redirect_enabled' => false,
                'redirect_url' => null,
                'force_https_redirect' => false,
            ],
        ]);
    }
}
