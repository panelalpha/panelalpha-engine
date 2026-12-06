<?php

namespace App\System\Project;

use App\Models\Domain;
use App\Models\User;

/**
 * The home entries that hold the document roots of a project's other domains: an addon domain or a subdomain served
 * from ~/<name>/public_html. A restore that replaces the home, or a push that overwrites it, is about the site it is
 * offered for; it used to move these aside with the rest, so those sites answered 403 while their domains were still
 * listed as healthy. Each entry is left where it is unless the incoming files bring their own (a backup taken while
 * the domain existed).
 */
final class OtherDomainRoots
{
    /** @return list<string> */
    public static function entries(User $account): array
    {
        $domains = $account->domains()->get();
        $main = $domains->first(static fn (Domain $domain): bool => $domain->type === 'main');
        $mainEntry = $main instanceof Domain ? self::topEntry($main->getDocumentRoot()) : null;

        $entries = [];
        foreach ($domains as $domain) {
            if (! $domain instanceof Domain || $domain->type === 'main') {
                continue;
            }
            $entry = self::topEntry($domain->getDocumentRoot());
            // A root inside the main site's own directory goes with that site.
            if ($entry !== null && $entry !== $mainEntry) {
                $entries[] = $entry;
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * The home entry the project's main site lives in (~/<entry>/...), as its document root names it; null when the
     * site is served from the home itself or a hidden entry, where the whole home is the site.
     */
    public static function siteEntry(User $account): ?string
    {
        return self::topEntry($account->getMainDomain()?->getDocumentRoot() ?? "/{$account->domain}/public_html");
    }

    /** The first path segment of a home-relative document root; null for the home itself or a hidden entry. */
    private static function topEntry(string $documentRoot): ?string
    {
        $first = explode('/', trim($documentRoot, '/'))[0];

        return $first === '' || str_starts_with($first, '.') ? null : $first;
    }
}
