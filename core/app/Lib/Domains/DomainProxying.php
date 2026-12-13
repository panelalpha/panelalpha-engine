<?php

namespace App\Lib\Domains;

use App\Exceptions\ProblemException;
use App\Models\Domain;
use App\Models\ProxyRule;

/**
 * A domain whose ports 80/443 an enabled proxy rule sends to the project's app serves no file from its document root:
 * the vhost proxies every request there. `pae domain:show` reads it the same way.
 */
final class DomainProxying
{
    public const DOCUMENT_ROOT_UNUSED = 'document_root_unused';

    public static function proxiesOnHttp(Domain $domain): bool
    {
        $names = array_values(array_unique(array_filter([$domain->domain, ...$domain->getAliases()], is_string(...))));

        return ProxyRule::query()
            ->where('transport', 'http')
            ->where('enabled', true)
            ->whereIn('server_name', $names)
            ->whereIn('listen_port', [80, 443])
            ->exists();
    }

    /**
     * Refuses a new document root on a domain that proxies to its app, where it would change nothing. The value it
     * already has passes, so a client that sends the whole domain back is not refused.
     *
     * @param  array{document_root?: string}  $params
     *
     * @throws ProblemException
     */
    public static function refuseDocumentRoot(Domain $domain, array $params): void
    {
        if (! array_key_exists('document_root', $params) || $params['document_root'] == $domain->getDocumentRoot()) {
            return;
        }
        if (! self::proxiesOnHttp($domain)) {
            return;
        }

        throw ProblemException::one('document_root', self::DOCUMENT_ROOT_UNUSED, "{$domain->domain} sends its requests "
            .'to the project\'s app (a proxy rule on port 80/443), so it serves no files from a document root and the '
            .'value would change nothing. Remove the proxy rule first to serve files from a folder.');
    }
}
