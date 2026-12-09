<?php

namespace App\Lib\Domains;

use App\Exceptions\ProjectBusyException;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * One of a project's addon domains made its main one. The old main domain stays as an addon and both keep answering
 * from their own document roots: a vhost is rendered from its own name and settings, never from which domain is the
 * main one, so a PHP hosting project changes rows only. A container project's app is also told the new name it lives
 * at, which the caller's redeploy applies.
 */
final class MainDomainSwitch
{
    public const NOT_ADDON = 'main_domain_switch_not_addon';

    /**
     * Why $domain cannot become the main domain, or null when it can or already is.
     *
     * @return ?array{code: string, message: string}
     */
    public static function refusal(User $user, Domain $domain): ?array
    {
        if ($domain->type === 'main') {
            return null;
        }
        if ($domain->type !== 'addon') {
            return ['code' => self::NOT_ADDON, 'message' => "{$domain->domain} is a subdomain: add the name as an addon domain to make it the main one."];
        }

        return HostDomain::claimRefusal((string) $user->username, (string) $domain->domain);
    }

    /**
     * @throws ProjectBusyException when another request changed the main domain since $user was read
     */
    public static function apply(User $user, Domain $domain): void
    {
        DB::transaction(static function () use ($user, $domain): void {
            MainDomainClaim::take($user, (string) $domain->domain);
            // Every other main row, so a project left with two by an earlier race is put right too.
            foreach ($user->domains()->getQuery()->where('type', 'main')->whereKeyNot($domain->getKey())->get() as $old) {
                /** @var Domain $old */
                $old->type = 'addon';
                $old->save();
            }
            $domain->type = 'main';
            $domain->save();
            $user->domain = $domain->domain;
            $user->syncOriginalAttribute('domain');
            $user->setDetails(['domain' => MainDomainRename::allocationFor((string) $domain->domain)]);
            $user->save();
        });
        self::routeToApp($user, $domain);
    }

    /** A container project's domain added before every domain was routed has no rules of its own yet. */
    private static function routeToApp(User $user, Domain $domain): void
    {
        if ($user->getTemplate() !== 'dind') {
            return;
        }
        $upstream = ProxyRule::generatedUpstreamOf((string) $user->username);
        if ($upstream === null) {
            return;
        }
        ProxyRule::ensureGeneratedHttpPair((string) $user->username, (string) $domain->domain, $upstream['port'], $upstream['protocol']);
        $domain->projectDomain()->rebuild();
    }
}
