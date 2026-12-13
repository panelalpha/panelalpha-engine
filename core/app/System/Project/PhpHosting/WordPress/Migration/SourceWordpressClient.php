<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use RuntimeException;
use Throwable;

/**
 * Source-site wp-admin and PanelAlpha Migrator client; never logs the password or token. Transfer routes need only
 * the site ({@see useSite}) and the plugin's token ({@see useSourceToken}), plugin changes a session ({@see logIn}).
 *
 * @psalm-type BatchResult = array{finalized: bool, current_phase: string|null, current_item: string|null, current_phase_percent: float, next_item: string|null, next_phase: string|null, sent_chunks: int, total_chunks: int}
 */
final class SourceWordpressClient
{
    /** PanelAlpha Migrator from the WordPress plugin directory: 1.2.1 and later install under this folder. */
    public const PLUGIN_SLUG = 'panelalpha-migrator';

    /** Its REST namespace, which only 1.2.1 and later serve; every route refuses a call without the site's token. */
    public const PLUGIN_NAMESPACE = 'panelalpha-migrator/v1';

    /** The first release the engine works with: the one that moved to this folder, namespace and token. */
    public const MIN_PLUGIN_VERSION = '1.2.1';

    /** The retired wordpress-migrator (up to 1.2.0): it shares wp-content/migrations, so it must not stay next to it. */
    public const RETIRED_PLUGIN_SLUG = 'wordpress-migrator';

    /** The retired plugin's REST namespace; a source serving only this one is refused as plugin_outdated. */
    public const RETIRED_PLUGIN_NAMESPACE = 'wp-migrator/v1';

    /** The token the plugin makes: bin2hex of 32 random bytes. */
    private const TOKEN_PATTERN = '/^[0-9a-f]{64}$/i';

    private string $homeUrl = '';

    private ?string $sourceToken = null;

    private string $restMode = SourceSite::REST_WP_JSON;

    private bool $adminSession = false;

    private int $batchRetrySleepSeconds = 5;

    public function __construct(
        private SourceHttpClient $http = new CurlSourceHttpClient,
    ) {}

    public function http(): SourceHttpClient
    {
        return $this->http;
    }

    public function homeUrl(): string
    {
        return $this->homeUrl;
    }

    /**
     * Talk to this site's REST API from now on. Keeps an existing wp-admin
     * session only when it belongs to the same site.
     */
    public function useSite(SourceSite $site): void
    {
        if ($site->url !== $this->homeUrl) {
            $this->adminSession = false;
        }

        $this->homeUrl = $site->url;
        $this->restMode = $site->restMode;
    }

    public function hasAdminSession(): bool
    {
        return $this->adminSession;
    }

    /**
     * The source plugin's token, sent on every transfer call.
     */
    public function useSourceToken(string $token): void
    {
        $this->sourceToken = $token;
    }

    /**
     * Tests may set this to 0 so fixture retries do not sleep.
     */
    public function setBatchRetrySleepSeconds(int $seconds): void
    {
        $this->batchRetrySleepSeconds = max(0, $seconds);
    }

    /**
     * The JSON body for POST …/remote-sync: ip resolves the destination to this engine while DNS still points
     * away, with insecure_tls since there is no certificate yet; force takes over a transfer holding the lock.
     *
     * @param  list<string>  $extraExclusions
     * @return array{
     *     destination_url: string,
     *     backup_database: true,
     *     backup_files: true,
     *     exclusions: string,
     *     force: bool,
     *     ip?: string,
     *     insecure_tls?: true,
     * }
     */
    public static function remoteSyncPayload(
        string $destinationSiteUrl,
        string $token,
        array $extraExclusions = ['wp-content/cache'],
        ?string $destinationIp = null,
        bool $force = false,
    ): array {
        $payload = [
            'destination_url' => rtrim($destinationSiteUrl, '/').'?token='.$token,
            'backup_database' => true,
            'backup_files' => true,
            'exclusions' => implode(',', [
                '*.log',
                'node_modules',
                '*.sql',
                ...$extraExclusions,
            ]),
            'force' => $force,
        ];

        return $destinationIp === null ? $payload : $payload + ['ip' => $destinationIp, 'insecure_tls' => true];
    }

    /**
     * The dashboard with its trailing slash: without it the origin's mod_dir answers a 301 built from its own scheme,
     * which behind a TLS-terminating proxy is `http://`, and the redirect guard refused the import as a downgrade.
     */
    private const ADMIN_PATH = '/wp-admin/';

    /**
     * Log into wp-admin and return the ajax nonce; cookies stay on $this->http. The admin e-mail check is
     * answered only with $confirmAdminEmail, since the session exists behind it and answering changes the site.
     *
     * @throws SourceCheckFailed on bad credentials, a missing nonce or a Cloudflare block
     */
    public function logIn(SourceSite $site, string $username, string $password, bool $confirmAdminEmail = true): string
    {
        $this->useSite($site);
        $home = $site->url;
        $loginUrl = $site->loginUrl ?? $home.'/wp-login.php';

        $query = http_build_query([
            'log' => $username,
            'pwd' => html_entity_decode($password),
            'wp-submit' => 'Log In',
        ]);

        $postResponse = $this->http->request('POST', $loginUrl, $query);
        if (WpAdminHtml::isCloudflareBlocked($postResponse->body)) {
            throw SourceCheckFailed::cloudflare();
        }

        if ($confirmAdminEmail && WpAdminHtml::isEmailVerificationAlert($postResponse->body)) {
            $this->submitEmailVerification($postResponse->body, $loginUrl);
            $this->http->request('POST', $loginUrl, $query);
        }

        $admin = $this->http->request('GET', $home.self::ADMIN_PATH);
        $nonce = WpAdminHtml::ajaxNonce($admin->body);
        if ($nonce === '') {
            throw SourceCheckFailed::loginFailed();
        }

        $this->adminSession = true;

        return $nonce;
    }

    /**
     * The REST index at a base URL in the given mode, or null when it is not a REST index.
     *
     * @return array<array-key, mixed>|null
     */
    public function restIndex(string $baseUrl, string $mode): ?array
    {
        $response = $this->http->request('GET', SourceSite::restUrlFor($baseUrl, $mode, '/'));
        if ($response->status < 200 || $response->status >= 300) {
            return null;
        }

        try {
            return $response->json();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Ask the plugin whether it accepts the token: `list-migrations` with X-Migrator-Token, which only reads. A
     * wp-admin session does not count there, since the call carries no REST nonce. Changes nothing on the source.
     *
     * @throws SourceCheckFailed unauthorized for a refused token, plugin_not_found without the route
     */
    public function assertPluginAcceptsToken(string $token): void
    {
        $this->assertSite();

        $response = $this->http->request(
            'GET',
            $this->endpoint(self::route('list-migrations')),
            null,
            ['X-Migrator-Token' => $token],
        );

        if ($response->status === 401 || $response->status === 403) {
            throw SourceCheckFailed::unauthorized();
        }
        if (! self::pluginAnswered($response)) {
            throw SourceCheckFailed::pluginNotFound();
        }
    }

    /**
     * Past the permission check the plugin answers itself, an error included;
     * a missing route is WordPress's `rest_no_route`.
     */
    private static function pluginAnswered(SourceHttpResponse $response): bool
    {
        if ($response->status >= 200 && $response->status < 300) {
            return true;
        }

        $code = self::restErrorCode($response);

        return $response->status >= 400 && $response->status < 500
            && $code !== null && $code !== 'rest_no_route';
    }

    /** Whether the plugin is installed on the source, active or not. */
    public function hasPlugin(string $slug = self::PLUGIN_SLUG): bool
    {
        $this->assertAdminSession();

        return $this->isListed($slug);
    }

    /**
     * Install the plugin from the WordPress plugin directory the way wp-admin does: the "Install Now" link of its
     * plugin information page, which carries the install nonce; the source downloads the current release itself.
     */
    public function installFromDirectory(): void
    {
        $this->assertAdminSession();

        $page = $this->http->request(
            'GET',
            $this->homeUrl.'/wp-admin/plugin-install.php?tab=plugin-information&plugin='.self::PLUGIN_SLUG,
        );
        $nonce = WpAdminHtml::installNonce($page->body, self::PLUGIN_SLUG);
        if ($nonce === null) {
            throw new RuntimeException(self::withNotice(
                'wp-admin on the source site did not offer to install PanelAlpha Migrator from the WordPress plugin directory',
                $page->body,
            ));
        }

        $install = $this->http->request('GET', $this->homeUrl.'/wp-admin/update.php?'.http_build_query([
            'action' => 'install-plugin',
            'plugin' => self::PLUGIN_SLUG,
            '_wpnonce' => $nonce,
        ]));
        if (! $this->isListed(self::PLUGIN_SLUG)) {
            throw new RuntimeException(self::withNotice(
                'The plugin installer on the source site did not leave PanelAlpha Migrator installed',
                $install->body,
            ));
        }
    }

    /**
     * Upload the release zip with WordPress's own Upload Plugin form, for a source whose installer cannot reach the
     * plugin directory; call {@see activatePlugin} next.
     */
    public function installPluginFromZip(string $zipPath): void
    {
        $this->assertAdminSession();

        $uploadPage = $this->http->request(
            'GET',
            $this->homeUrl.'/wp-admin/plugin-install.php?tab=upload',
        );
        $inputs = WpAdminHtml::inputs($uploadPage->body);
        $nonce = $inputs['_wpnonce'] ?? null;
        if (! is_string($nonce) || $nonce === '') {
            throw new RuntimeException(
                'Could not retrieve nonce for plugin upload. Make sure you are logged in.'
            );
        }

        if (! is_file($zipPath)) {
            throw new RuntimeException('Migrator install zip is missing: '.$zipPath);
        }

        $upload = $this->http->postMultipart(
            $this->homeUrl.'/wp-admin/update.php?action=upload-plugin&overwrite=update-plugin',
            [
                '_wpnonce' => $nonce,
                '_wp_http_referer' => '/wp-admin/plugin-install.php',
                'pluginzip' => new \CURLFile($zipPath, 'application/x-zip-compressed', self::PLUGIN_SLUG.'.zip'),
                'install-plugin-submit' => 'Install Now',
            ],
        );

        if (! $this->isListed(self::PLUGIN_SLUG)) {
            throw new RuntimeException(self::withNotice(
                'Source plugin upload did not leave PanelAlpha Migrator installed',
                $upload->body,
            ));
        }
    }

    /** The version wp-admin prints for PanelAlpha Migrator on its plugins page; null when it shows none. */
    public function installedPluginVersion(): ?string
    {
        $this->assertAdminSession();

        $list = $this->http->request('POST', $this->homeUrl.'/wp-admin/plugins.php');

        return WpAdminHtml::pluginVersions($list->body)[self::PLUGIN_SLUG] ?? null;
    }

    /**
     * The token of the plugin on the source, as its Migrator page hands it to the page's script. A plugin without one
     * makes it there, as the page's own button does: `token/generate-and-save` with the page's REST nonce.
     */
    public function migratorToken(): string
    {
        $this->assertAdminSession();

        $page = $this->http->request('GET', $this->homeUrl.'/wp-admin/admin.php?page='.self::PLUGIN_SLUG);
        $data = WpAdminHtml::migratorScriptData($page->body);
        $token = $data['token'] ?? null;
        if (is_string($token) && preg_match(self::TOKEN_PATTERN, $token) === 1) {
            return $token;
        }

        $nonce = $data['nonce'] ?? null;
        if (! is_string($nonce) || $nonce === '') {
            throw new RuntimeException(
                'The PanelAlpha Migrator page in the source wp-admin shows neither a token nor the REST nonce to make one'
            );
        }

        $made = $this->restCall('POST', self::route('token/generate-and-save'), [], ['X-WP-Nonce' => $nonce])['token'] ?? null;
        if (! is_string($made) || preg_match(self::TOKEN_PATTERN, $made) !== 1) {
            throw new RuntimeException('PanelAlpha Migrator on the source site did not make a token');
        }

        return $made;
    }

    private function isListed(string $slug): bool
    {
        $list = $this->http->request('POST', $this->homeUrl.'/wp-admin/plugins.php');
        $plugins = WpAdminHtml::plugins($list->body);

        return isset($plugins['inactive'][$slug]) || isset($plugins['active'][$slug]);
    }

    /**
     * WordPress answers a refused install with its own sentence, which names the precondition: a site that forbids
     * plugin installs, or a proxy in front of wp-admin that answers the request itself.
     */
    private static function withNotice(string $message, string $html): string
    {
        $notice = WpAdminHtml::errorNotice($html);

        return $notice === '' ? $message : $message.': '.$notice;
    }

    public function activatePlugin(string $slug = self::PLUGIN_SLUG): void
    {
        $this->assertAdminSession();

        $list = $this->http->request('POST', $this->homeUrl.'/wp-admin/plugins.php');
        $plugins = WpAdminHtml::plugins($list->body);

        if (isset($plugins['active'][$slug])) {
            return;
        }
        if (! isset($plugins['inactive'][$slug])) {
            throw new RuntimeException('Plugin "'.$slug.'" is not installed on the source site');
        }

        $this->http->request('POST', $this->homeUrl.'/wp-admin/'.$plugins['inactive'][$slug]);

        $list = $this->http->request('POST', $this->homeUrl.'/wp-admin/plugins.php');
        $plugins = WpAdminHtml::plugins($list->body);
        if (! isset($plugins['active'][$slug])) {
            throw new RuntimeException('Plugin "'.$slug.'" could not be activated on the source site');
        }
    }

    /** Whether the plugin was there to delete; one the source does not have is left as it is. */
    public function deletePlugin(string $slug = self::PLUGIN_SLUG): bool
    {
        $this->assertAdminSession();

        $list = $this->http->request('POST', $this->homeUrl.'/wp-admin/plugins.php');
        $plugins = WpAdminHtml::plugins($list->body);

        if (isset($plugins['active'][$slug])) {
            $this->http->request('POST', $this->homeUrl.'/wp-admin/'.$plugins['active'][$slug]);
            $list = $this->http->request('POST', $this->homeUrl.'/wp-admin/plugins.php');
            $ajaxNonce = WpAdminHtml::ajaxNonce($list->body);
        } elseif (isset($plugins['inactive'][$slug])) {
            $ajaxNonce = WpAdminHtml::ajaxNonce($list->body);
        } else {
            return false;
        }

        $pluginFile = $slug.'/'.$slug.'.php';
        $query = http_build_query([
            'action' => 'delete-plugin',
            'plugin' => $pluginFile,
            'slug' => $slug,
            '_ajax_nonce' => $ajaxNonce,
        ]);
        $this->http->request('POST', $this->homeUrl.'/wp-admin/admin-ajax.php', $query);

        return true;
    }

    /**
     * POST remote-sync. Returns the plugin response including migration_id.
     *
     * @param  list<string>  $extraExclusions
     * @return array<array-key, mixed>
     */
    public function remoteSync(
        string $destinationSiteUrl,
        string $token,
        array $extraExclusions = ['wp-content/cache'],
        ?string $destinationIp = null,
        bool $force = false,
    ): array {
        $this->assertSite();

        $params = self::remoteSyncPayload($destinationSiteUrl, $token, $extraExclusions, $destinationIp, $force);

        return $this->pluginCall('POST', self::route('remote-sync'), $params);
    }

    /**
     * The migration a refused remote-sync names as holding the source's lock,
     * in the plugin's own wording; null for any other failure.
     */
    public static function lockHolder(Throwable $failure): ?string
    {
        return preg_match('/Another migration is already in progress\. Migration ID: ([A-Za-z0-9_]+)/', $failure->getMessage(), $match) === 1
            ? $match[1]
            : null;
    }

    /**
     * One process-batch call with the panel's 3-attempt retry; an aborted request is not retried.
     *
     * @return array{
     *     finalized: bool,
     *     current_phase: string|null,
     *     current_item: string|null,
     *     current_phase_percent: float,
     *     next_item: string|null,
     *     next_phase: string|null,
     *     sent_chunks: int,
     *     total_chunks: int,
     * }
     */
    public function processBatch(string $migrationId): array
    {
        $this->assertSite();

        $result = self::emptyBatchResult();

        $attempts = 3;
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $response = $this->runProcessBatch($migrationId);

                return self::batchResult($result, $response);
            } catch (Throwable $e) {
                if ($i === $attempts - 1 || $e instanceof SourceRequestAborted) {
                    throw $e;
                }
                if ($this->batchRetrySleepSeconds > 0) {
                    sleep($this->batchRetrySleepSeconds);
                }
            }
        }

        return $result;
    }

    /**
     * Ask the plugin to stop the migration (`backup/stop`), with the site's
     * token; it sends nothing more until asked again.
     */
    public function stopMigration(string $migrationId, string $token): void
    {
        $this->assertSite();

        $response = $this->http->request(
            'POST',
            $this->endpoint(self::route('backup/stop')),
            json_encode(['migration_id' => $migrationId], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'X-Migrator-Token' => $token],
        );
        $this->parsePluginResponse($response);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function migrationStatus(string $migrationId): array
    {
        $this->assertSite();

        $response = $this->pluginCall('GET', self::route('remote-sync/status/'.rawurlencode($migrationId)));
        $status = $response['status'] ?? [];

        return is_array($status) ? $status : [];
    }

    /**
     * @return bool true when a file was transferred; false when success but not transferred
     */
    public function transferHtaccess(string $migrationId): bool
    {
        $this->assertSite();

        $response = $this->pluginCall('POST', self::route('transfer-htaccess'), ['migration_id' => $migrationId]);

        if (($response['success'] ?? false) === false) {
            throw new RuntimeException(
                is_string($response['message'] ?? null)
                    ? $response['message']
                    : 'Failed to transfer .htaccess file.'
            );
        }

        if ($response['success'] === true && ($response['transferred'] ?? false) === false) {
            return false;
        }

        return true;
    }

    /** @psalm-return BatchResult */
    private static function emptyBatchResult(): array
    {
        return [
            'finalized' => false,
            'current_phase' => null,
            'current_item' => null,
            'current_phase_percent' => 0.00,
            'next_item' => null,
            'next_phase' => null,
            'sent_chunks' => 0,
            'total_chunks' => 0,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $response
     *
     * @psalm-param BatchResult $result
     *
     * @psalm-return BatchResult
     */
    private static function batchResult(array $result, array $response): array
    {
        $progress = $response['progress'] ?? [];
        $result['finalized'] = (bool) ($response['finalized'] ?? false);
        $result['current_phase'] = isset($response['phase']) && is_string($response['phase'])
            ? $response['phase']
            : null;
        $result['current_item'] = is_array($progress)
            ? ($progress['current_item'] ?? null)
            : null;
        $result['next_item'] = is_array($progress)
            ? ($progress['next_item'] ?? null)
            : null;
        $result['current_phase_percent'] = is_array($progress)
            ? (float) ($progress['percentage'] ?? 0.00)
            : 0.00;
        $result['next_phase'] = isset($response['next_phase']) && is_string($response['next_phase'])
            ? $response['next_phase']
            : null;
        $result['sent_chunks'] = self::chunkCount($progress, 'sent_chunks');
        $result['total_chunks'] = self::chunkCount($progress, 'total_chunks');

        return $result;
    }

    private static function chunkCount(mixed $progress, string $key): int
    {
        return is_array($progress) && is_numeric($progress[$key] ?? null) ? (int) $progress[$key] : 0;
    }

    /** A route below the plugin's namespace, e.g. `remote-sync`. */
    private static function route(string $path): string
    {
        return '/'.self::PLUGIN_NAMESPACE.'/'.$path;
    }

    private function changeRestMode(): void
    {
        $this->restMode = $this->restMode === SourceSite::REST_WP_JSON
            ? SourceSite::REST_QUERY
            : SourceSite::REST_WP_JSON;
    }

    /**
     * @param  array<string, string>  $query
     */
    private function endpoint(string $route, array $query = []): string
    {
        return SourceSite::restUrlFor($this->homeUrl, $this->restMode, $route, $query);
    }

    private static function restErrorCode(SourceHttpResponse $response): ?string
    {
        try {
            $code = $response->json()['code'] ?? null;
        } catch (Throwable) {
            return null;
        }

        return is_string($code) ? $code : null;
    }

    /**
     * One call to a transfer route, with the source token.
     *
     * @param  array<array-key, mixed>|null  $params
     * @return array<array-key, mixed>
     */
    private function pluginCall(string $method, string $route, ?array $params = null): array
    {
        return $this->restCall($method, $route, $params, ['X-Migrator-Token' => $this->requireSourceToken()]);
    }

    /**
     * One call to a plugin route, sent again in the other REST mode only when it did not reach the plugin; an answer
     * from the plugin itself, an error included, is never sent again.
     *
     * @param  array<array-key, mixed>|null  $params
     * @param  array<string, string>  $headers
     * @return array<array-key, mixed>
     */
    private function restCall(string $method, string $route, ?array $params, array $headers): array
    {
        $body = $params === null ? null : json_encode((object) $params, JSON_THROW_ON_ERROR);
        $headers += $body === null ? [] : ['Content-Type' => 'application/json'];

        $response = $this->sendToPlugin($method, $route, $body, $headers);
        if ($response === null || ! self::reachedPlugin($response)) {
            $this->changeRestMode();
            $response = $this->http->request($method, $this->endpoint($route), $body, $headers);
        }

        return $this->parsePluginResponse($response);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function sendToPlugin(string $method, string $route, ?string $body, array $headers): ?SourceHttpResponse
    {
        try {
            return $this->http->request($method, $this->endpoint($route), $body, $headers);
        } catch (SourceRequestAborted $e) {
            throw $e;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A JSON answer other than WordPress's `rest_no_route` came from the plugin.
     */
    private static function reachedPlugin(SourceHttpResponse $response): bool
    {
        try {
            return ($response->json()['code'] ?? null) !== 'rest_no_route';
        } catch (Throwable) {
            return false;
        }
    }

    private function requireSourceToken(): string
    {
        if ($this->sourceToken === null || $this->sourceToken === '') {
            throw new RuntimeException('The source plugin token is not set; no transfer call goes out without it');
        }

        return $this->sourceToken;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function runProcessBatch(string $migrationId): array
    {
        return $this->pluginCall('POST', self::route('remote-sync/process-batch'), ['migration_id' => $migrationId]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parsePluginResponse(SourceHttpResponse $response): array
    {
        $decoded = $response->json();
        $httpCode = $response->status;

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = isset($decoded['message']) && is_string($decoded['message'])
                ? strip_tags($decoded['message'])
                : 'Unknown error from migrator plugin';
            throw new SourcePluginRefused($message, is_string($decoded['code'] ?? null) ? $decoded['code'] : null);
        }

        return $decoded;
    }

    private function assertSite(): void
    {
        if ($this->homeUrl === '') {
            throw new RuntimeException('Source WordPress site is not resolved');
        }
    }

    private function assertAdminSession(): void
    {
        if (! $this->adminSession) {
            throw new RuntimeException('Source WordPress client is not logged in');
        }
    }

    private function submitEmailVerification(string $response, string $loginUrl): void
    {
        $inputs = WpAdminHtml::inputs($response);
        if (
            ! isset(
                $inputs['confirm_admin_email_nonce'],
                $inputs['_wp_http_referer'],
                $inputs['redirect_to'],
            )
        ) {
            return;
        }

        $query = http_build_query([
            'confirm_admin_email_nonce' => $inputs['confirm_admin_email_nonce'],
            'redirect_to' => $inputs['redirect_to'],
            '_wp_http_referer' => $inputs['_wp_http_referer'],
            'correct-admin-email' => 'The+email+is+correct',
        ], '', '&', PHP_QUERY_RFC3986);

        $this->http->request(
            'POST',
            $loginUrl.'?action=confirm_admin_email',
            $query,
        );
    }
}
