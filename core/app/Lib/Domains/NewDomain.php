<?php

namespace App\Lib\Domains;

use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\Rules\DomainName;
use App\System\Services\Webserver\PanelHostNames;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The rules an addon or subdomain must pass before it is created, shared by `POST /projects/{project}/domains`
 * and `domain:create`; each caller decides the order it asks in and how it words a refusal.
 */
final class NewDomain
{
    public const INVALID_DOMAIN = 'invalid_domain';

    public const DOMAIN_EXISTS = 'domain_exists';

    public const INVALID_ALIAS = 'invalid_alias';

    public const ALIAS_EXISTS = 'alias_exists';

    /** The code for an alias that is the domain itself. */
    public const SELF_ALIAS = 'self_alias';

    /** The code for a name still under `www.` once its one `www.` is taken off, such as `www.www.example.com`. */
    public const WWW_TWICE = 'www_twice';

    /** The code for a name below a domain another project holds. */
    public const IN_OTHER_PROJECT = 'domain_in_other_project';

    /** The code for a name the panel's own project holds. */
    public const PANEL_ADDRESS = 'panel_address';

    /** The code for a name under panelalpha.online, which only PanelAlpha Online registers and serves. */
    public const PROXY_ZONE = 'domain_proxy_zone';

    /** One lock for every name on the engine: a name belongs to one domain of one project. */
    public const NAMES_LOCK = 'domain-names';

    /** How long the names lock lives if its holder dies; a check and an insert take far less. */
    public const NAMES_LOCK_SECONDS = 30;

    /**
     * Aliases one domain may have. Every name a project owns goes into its vhosts' cookie checks, and a few hundred
     * of them once made a config nginx refused for every site on the host.
     */
    public const MAX_ALIASES = 100;

    /**
     * `www.example.com` is created as `example.com`, with the www name kept
     * as one of its aliases.
     *
     * @param  array<mixed>  $aliases
     * @return array{0: string, 1: array<mixed>}
     */
    public static function withoutWww(string $domain, array $aliases): array
    {
        if (Str::startsWith($domain, 'www.')) {
            if (! in_array($domain, $aliases)) {
                $aliases[] = $domain;
            }
            $domain = Str::after($domain, 'www.');
        }

        return [$domain, $aliases];
    }

    /**
     * Whether $domain is a name below $parent: `shop.example.com` is below `example.com`, `evil-example.com` and
     * `example.com` itself are not. A subdomain must be one, or its parent could not be deleted while a name that is
     * not under it lives on.
     */
    public static function isBelow(string $domain, string $parent): bool
    {
        $parent = strtolower(trim($parent, '.'));

        return $parent !== '' && str_ends_with(strtolower(rtrim($domain, '.')), '.'.$parent);
    }

    /** The limit this project has already used up for the type, or null when there is room. */
    public static function reachedLimit(User $user, string $type): ?int
    {
        $limit = match ($type) {
            'addon' => $user->getAddonDomainsLimit(),
            'sub' => $user->getSubdomainsLimit(),
            default => null,
        };
        if ($limit === null) {
            return null;
        }

        /** @var int $count */
        $count = $user->domains()->getQuery()->where('type', $type)->count();

        return ResourceLimit::reached($limit, $count);
    }

    /**
     * Runs $work, which checks the names ({@see nameProblem()}) and inserts the domain, while no other create does
     * the same, so two creates of one name sent together cannot both pass the check.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws LockTimeoutException when another create holds the lock for longer than $wait seconds
     */
    public static function holdNames(int $wait, callable $work): mixed
    {
        return Cache::lock(self::NAMES_LOCK, self::NAMES_LOCK_SECONDS)->block($wait, $work);
    }

    /**
     * The first problem with the names, as [kind, name], or null. Checked in
     * the order both callers always used: the domain, then each alias. The name is stored without its one `www.`,
     * which becomes an alias; a second one would leave the name under it unserved and yet refused to every other project.
     * What is left must still have two labels, as an alias must: `www.intranet` would serve every request for `intranet`.
     *
     * @param  array<mixed>  $aliases
     * @return ?array{0: string, 1: mixed}
     */
    public static function nameProblem(string $domain, array $aliases): ?array
    {
        if (! DomainName::isAliasName($domain)) {
            return [self::INVALID_DOMAIN, $domain];
        }
        if (str_starts_with(strtolower($domain), 'www.')) {
            return [self::WWW_TWICE, $domain];
        }
        if (Domain::domainOrAliasExists($domain) || self::isProjectName($domain)) {
            return [self::DOMAIN_EXISTS, $domain];
        }

        foreach ($aliases as $alias) {
            if (! DomainName::isAliasName($alias)) {
                return [self::INVALID_ALIAS, $alias];
            }
            if (is_string($alias) && strcasecmp($alias, $domain) === 0) {
                return [self::SELF_ALIAS, $alias];
            }
            if (Domain::domainOrAliasExists($alias) || self::isProjectName($alias)) {
                return [self::ALIAS_EXISTS, $alias];
            }
        }

        return null;
    }

    /**
     * Whether $name is a project's own name (`users.domain`) other than $exceptUserId's. A main domain rename claims it
     * there before its domain row is saved, so the domain rows alone would let another project take it meanwhile.
     */
    public static function isProjectName(mixed $name, ?int $exceptUserId = null): bool
    {
        if (! is_string($name) || $name === '') {
            return false;
        }
        $query = User::query()->where('domain', $name);
        if ($exceptUserId !== null) {
            $query->whereKeyNot($exceptUserId);
        }

        return $query->exists();
    }

    /**
     * The server's own name among the names, when the project may not hold it.
     *
     * @param  array<mixed>  $aliases
     * @return ?array{field: string, code: string, message: string}
     */
    public static function claimProblem(string $username, string $domain, array $aliases): ?array
    {
        foreach (['domain' => [$domain], 'aliases' => $aliases] as $field => $names) {
            foreach ($names as $name) {
                $refusal = is_string($name) ? (HostDomain::claimRefusal($username, $name) ?? SitesBaseDomain::refusal($name)) : null;
                if ($refusal !== null) {
                    return ['field' => $field] + $refusal;
                }
            }
        }

        return null;
    }

    /**
     * A name under panelalpha.online as a refusal, or null. The proxy serves only the names registered with it, and
     * only a project's create or a tunnel registers one; a domain merely named so is served by nothing.
     *
     * @return ?array{code: string, message: string}
     */
    public static function proxyZoneProblem(string $domain): ?array
    {
        if (! DomainPlan::inOnlineZone($domain)) {
            return null;
        }

        return [
            'code' => self::PROXY_ZONE,
            'message' => "{$domain} is under ".DomainPlan::PANELALPHA_ONLINE.', whose names are registered with '
                .'PanelAlpha Online and served through its proxy, so it cannot be given as a domain here. Add it as a '
                .'tunnel of an existing domain instead, or use a domain of your own.',
        ];
    }

    /**
     * The first name below or above a domain another project holds, as a refusal, or null, so no project serves a
     * name inside a zone another project owns. The nearest name above decides, so a project may still use names below
     * its own domain when that domain is itself inside another project's (`www.staging.example.com` for the owner of
     * `staging.example.com`). A live project and its staging copies count as one owner. Names a project already holds
     * are not taken away.
     *
     * $domain is null when only aliases are added to a domain the project already has.
     *
     * @param  array<mixed>  $aliases
     * @return ?array{field: string, code: string, message: string}
     */
    public static function zoneProblem(User $user, ?string $domain, array $aliases): ?array
    {
        $owners = null;
        foreach (['domain' => $domain === null ? [] : [$domain], 'aliases' => $aliases] as $field => $names) {
            foreach ($names as $name) {
                if (! is_string($name)) {
                    continue;
                }
                $owners ??= self::sameOwner($user);
                $parent = self::nearestHeldParent($name);
                if ($parent !== null && ! in_array((int) $parent[0]->user_id, $owners, true) && ! self::isPanelOnEngineName($parent)) {
                    return [
                        'field' => $field,
                        'code' => self::IN_OTHER_PROJECT,
                        'message' => "{$name} is under {$parent[1]}, which belongs to another project, so only that project can use names under it.",
                    ];
                }
                $below = self::nameHeldBelow($name, $owners);
                if ($below !== null) {
                    return [
                        'field' => $field,
                        'code' => self::IN_OTHER_PROJECT,
                        'message' => "{$below} is under {$name} and belongs to another project, so {$name} can only be used by that project.",
                    ];
                }
            }
        }

        return null;
    }

    /**
     * The domain that holds the nearest name above $name, as its own name or as an alias, with that name; null when
     * no project holds one. A top-level label alone is never a parent.
     *
     * @return ?array{0: Domain, 1: string}
     */
    private static function nearestHeldParent(string $name): ?array
    {
        $labels = explode('.', strtolower(trim($name, '.')));
        for ($i = 1; $i < count($labels) - 1; $i++) {
            $parent = implode('.', array_slice($labels, $i));
            /** @var ?Domain $holder */
            $holder = Domain::query()
                ->where('domain', $parent)
                ->orWhereJsonContains('details->aliases', $parent)
                ->first();
            if ($holder !== null) {
                return [$holder, $parent];
            }
        }

        return null;
    }

    /**
     * Whether $parent is the engine's own name held by the panel project. The engine names new projects under that
     * name, so the panel holding it as its address must not close the zone to them; the name itself stays the panel's.
     *
     * @param  array{0: Domain, 1: string}  $parent
     */
    private static function isPanelOnEngineName(array $parent): bool
    {
        $engineName = DomainPlan::engineName(['cert_domain' => Setting::get('cert_domain'), 'default_ipv4' => Setting::get('default_ipv4')]);
        if ($engineName === null || $parent[1] !== $engineName) {
            return false;
        }
        $owner = User::query()->find($parent[0]->user_id);

        return $owner instanceof User && PanelHostNames::isPanel($owner);
    }

    /**
     * A name below $name that a project other than $owners holds, as its own name or as an alias, or null. The query
     * only narrows the rows; the suffix is compared on each name.
     *
     * @param  list<int>  $owners
     */
    private static function nameHeldBelow(string $name, array $owners): ?string
    {
        $suffix = '.'.strtolower(trim($name, '.'));
        $holders = Domain::query()
            ->whereNotIn('user_id', $owners)
            ->where(fn (Builder $query): Builder => $query->where('domain', 'like', '%'.$suffix)->orWhere('details', 'like', '%'.$suffix.'"%'))
            ->get();
        /** @var Domain $holder */
        foreach ($holders as $holder) {
            foreach ([$holder->domain, ...$holder->getAliases()] as $held) {
                if (str_ends_with(strtolower($held), $suffix)) {
                    return $held;
                }
            }
        }

        return null;
    }

    /**
     * The ids of the projects that count as $user's own: the live project and every staging copy of it.
     *
     * @return list<int>
     */
    private static function sameOwner(User $user): array
    {
        $live = (int) ($user->staging ?? $user->getKey());
        $copies = User::query()->where('staging', $live)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        return array_values(array_unique([$live, (int) $user->getKey(), ...$copies]));
    }

    /**
     * The `details` a new domain starts with; a subdomain records its parent, which keeps the parent from being
     * deleted under it. Each alias is kept once, as it would otherwise repeat in the vhost's `server_name`.
     *
     * @param  array<mixed>  $aliases
     * @return array<string, mixed>
     */
    public static function details(string $domain, bool $sslDisabled, array $aliases, ?string $parentDomain = null): array
    {
        $details = [
            'document_root' => "/{$domain}/public_html",
            'redirect_enabled' => false,
            'redirect_url' => null,
            'force_https_redirect' => false,
            'ssl_disabled' => $sslDisabled,
            'aliases' => array_values(array_unique($aliases, SORT_REGULAR)),
        ];

        return $parentDomain === null ? $details : $details + ['parent_domain' => $parentDomain];
    }

    /**
     * The first name the panel's own project holds, as a refusal that says so, or null.
     *
     * @param  array<mixed>  $aliases
     * @return ?array{field: string, code: string, message: string}
     */
    public static function panelAddressProblem(User $user, ?string $domain, array $aliases): ?array
    {
        foreach (['domain' => $domain === null ? [] : [$domain], 'aliases' => $aliases] as $field => $names) {
            foreach ($names as $name) {
                if (is_string($name) && self::heldByPanel($user, $name)) {
                    return [
                        'field' => $field,
                        'code' => self::PANEL_ADDRESS,
                        'message' => "{$name} is the panel's own address on this server, so no project can use it.",
                    ];
                }
            }
        }

        return null;
    }

    private static function heldByPanel(User $user, string $name): bool
    {
        $holder = Domain::findByNameOrAlias(strtolower(trim($name)));
        if ($holder === null || (int) $holder->user_id === (int) $user->id) {
            return false;
        }
        $owner = User::query()->find($holder->user_id);

        return $owner instanceof User && PanelHostNames::isPanel($owner);
    }
}
