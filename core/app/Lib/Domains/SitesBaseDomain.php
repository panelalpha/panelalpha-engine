<?php

namespace App\Lib\Domains;

use App\Lib\Project\PublicRouting\HostDomain;
use App\Models\Setting;

/**
 * The zones new projects are named under: the engine's `sites_base_domain` and the shared panelalpha.online and
 * panelalpha.direct. No project may hold one: a name below a domain another project holds is refused, so it would
 * block every `<name>.<base>` on the host.
 *
 * The server's own name, which may also be a base, stays {@see HostDomain}'s to grant.
 */
final class SitesBaseDomain
{
    public const CODE = 'sites_base_domain';

    /**
     * Why no project may add $name, or null.
     *
     * @return ?array{code: string, message: string}
     */
    public static function refusal(string $name): ?array
    {
        $name = self::normalise($name);
        if ($name === '' || $name === HostDomain::name()) {
            return null;
        }
        if (! in_array($name, self::bases(), true)) {
            return null;
        }

        return [
            'code' => self::CODE,
            'message' => "{$name} is the domain this engine names projects under: a project holding it would serve its "
                .'site there and keep every other project from the names under it, so no project can use it.',
        ];
    }

    /** @return list<string> */
    private static function bases(): array
    {
        $bases = [DomainPlan::PANELALPHA_ONLINE, DomainPlan::PANELALPHA_DIRECT];
        $configured = self::normalise((string) Setting::get('default_wildcard_domain'));
        if ($configured !== '') {
            $bases[] = $configured;
        }

        return $bases;
    }

    /** As the setting is saved: lowercase, no surrounding dots or spaces, and no `*.` a wildcard was written with. */
    private static function normalise(string $name): string
    {
        $name = strtolower(trim($name, " \t\n\r\0\x0B."));

        return str_starts_with($name, '*.') ? substr($name, 2) : $name;
    }
}
