<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use Throwable;

/**
 * Finds the source WordPress through a login page and logs in. When no candidate works the failure that got furthest is
 * thrown, so a wrong password reads as `login_failed`, not `not_wordpress`.
 */
final class SourceSiteResolver
{
    public function __construct(private SourceWordpressClient $client) {}

    /**
     * Read the home from each candidate login page, confirm it through the REST
     * index, and log in. The client keeps the session. A site serving only the
     * retired wordpress-migrator is refused once logged in.
     *
     * @throws SourceCheckFailed
     */
    public function logIn(SourceAccess $access, bool $confirmAdminEmail = true): SourceSite
    {
        $failure = null;
        $tried = [];
        foreach (self::loginCandidates($access) as $candidate) {
            try {
                $site = $this->siteBehindLoginPage($candidate);
                if (isset($tried[$site->url.' '.$site->loginUrl])) {
                    continue;
                }
                $tried[$site->url.' '.$site->loginUrl] = true;
                $this->client->logIn($site, (string) $access->username, (string) $access->password, $confirmAdminEmail);
            } catch (Throwable $e) {
                $failure = SourceCheckFailed::furthest($failure, SourceCheckFailed::from($e));

                continue;
            }

            $this->refuseRetiredPluginOnly($site);

            return $site;
        }

        throw $failure ?? SourceCheckFailed::notWordpress('No WordPress login page found for '.$access->url);
    }

    /**
     * The retired wordpress-migrator shares wp-content/migrations with PanelAlpha Migrator, so the import does not put
     * one next to it while only the retired one is active; with PanelAlpha Migrator active as well, that one is used.
     *
     * @throws SourceCheckFailed plugin_outdated
     */
    private function refuseRetiredPluginOnly(SourceSite $site): void
    {
        $namespaces = (array) ($this->client->restIndex($site->url, $site->restMode)['namespaces'] ?? []);
        if (
            in_array(SourceWordpressClient::RETIRED_PLUGIN_NAMESPACE, $namespaces, true)
            && ! in_array(SourceWordpressClient::PLUGIN_NAMESPACE, $namespaces, true)
        ) {
            throw SourceCheckFailed::pluginOutdated();
        }
    }

    /**
     * The site a login page belongs to, confirmed as WordPress by its REST index.
     *
     * @throws SourceCheckFailed
     */
    public function siteBehindLoginPage(string $loginPageUrl): SourceSite
    {
        $page = $this->client->http()->request('GET', $loginPageUrl);
        if (WpAdminHtml::isCloudflareBlocked($page->body)) {
            throw SourceCheckFailed::cloudflare();
        }

        $pageUrl = $page->effectiveUrl ?? $loginPageUrl;
        $home = WpAdminHtml::wpHomeUrl($page->body);
        if ($page->status >= 400 || $home === null) {
            throw SourceCheckFailed::notWordpress('No WordPress login page at '.$loginPageUrl);
        }

        $home = rtrim(SourceFetchGuard::resolveRedirect($pageUrl, $home), '/');
        $action = WpAdminHtml::loginFormAction($page->body);
        $loginUrl = $action === null ? $pageUrl : SourceFetchGuard::resolveRedirect($pageUrl, $action);

        return new SourceSite($home, $loginUrl, $this->confirmedRestMode($home));
    }

    /**
     * The REST mode under which the site's index names this same home.
     *
     * @throws SourceCheckFailed
     */
    private function confirmedRestMode(string $home): string
    {
        foreach (SourceSite::REST_MODES as $mode) {
            $index = $this->client->restIndex($home, $mode);
            if ($index !== null && self::sameUrl($index['home'] ?? null, $home)) {
                return $mode;
            }
        }

        throw SourceCheckFailed::notWordpress('The WordPress REST API does not confirm '.$home);
    }

    /**
     * With `login_url`: it, its directory's wp-login.php, wp-login.php under it, then under the site URL. Without:
     * the site URL's wp-login.php, the URL itself (a login path or wp-admin), then its directory's wp-login.php.
     *
     * @return list<string>
     */
    public static function loginCandidates(SourceAccess $access): array
    {
        // A path goes before a query or a fragment: `https://example.com/x?a=1` was asked for at
        // `https://example.com/x?a=1/wp-login.php` and never validated. The URL itself is asked as given.
        $url = rtrim(self::withoutQuery($access->url), '/');
        if ($access->loginUrl === null) {
            return self::validUrls([$url.'/wp-login.php', rtrim($access->url, '/'), dirname($url).'/wp-login.php']);
        }

        $login = rtrim(self::withoutQuery($access->loginUrl), '/');

        return self::validUrls([
            rtrim($access->loginUrl, '/'),
            dirname($login).'/wp-login.php',
            $login.'/wp-login.php',
            $url.'/wp-login.php',
        ]);
    }

    /** $url up to its query or fragment. */
    private static function withoutQuery(string $url): string
    {
        return (string) preg_replace('/[?#].*$/s', '', $url);
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private static function validUrls(array $urls): array
    {
        $valid = [];
        foreach (array_unique($urls) as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            if (filter_var($url, FILTER_VALIDATE_URL) !== false && is_string($host) && $host !== '') {
                $valid[] = $url;
            }
        }

        return $valid;
    }

    private static function sameUrl(mixed $a, string $b): bool
    {
        return is_string($a) && strcasecmp(rtrim($a, '/'), rtrim($b, '/')) === 0;
    }
}
