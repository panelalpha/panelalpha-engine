<?php

namespace Tests\Unit\WordpressMigration;

use App\System\Project\PhpHosting\WordPress\Migration\SourceCheckFailed;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourceSite;
use App\System\Project\PhpHosting\WordPress\Migration\SourceWordpressClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FakeSourceHttpClient;

/**
 * Where the source client stops: a blocked login, a REST index or plugin that does not answer, a wp-admin that
 * offers no install or refuses the upload, a retired plugin that stays, a plugin that is missing, a Migrator page
 * without a token, and a transfer the plugin refuses.
 */
class SourceWordpressClientRefusalsTest extends TestCase
{
    private const HOME = 'https://shop.example.com';

    private FakeSourceHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeSourceHttpClient();
    }

    public function test_a_login_cloudflare_answers_is_a_cloudflare_block(): void
    {
        $this->answer('<html><body><form id="wsidchk-form"><input id="wsidchk" name="v"></form></body></html>');

        try {
            (new SourceWordpressClient($this->http))->logIn(new SourceSite(self::HOME), 'admin', 'secret');
            $this->fail('a Cloudflare challenge must stop the login');
        } catch (SourceCheckFailed $e) {
            $this->assertSame(SourceCheckFailed::CLOUDFLARE, $e->errorType());
        }

        $this->assertSame([['POST', self::HOME.'/wp-login.php']], $this->requests());
    }

    public function test_an_admin_email_check_without_its_form_fields_is_not_answered(): void
    {
        $this->answer('<html><form action="'.self::HOME.'/wp-login.php?action=confirm_admin_email" method="post"></form></html>');
        $this->answer('');
        $this->answer('<html><script>var s={"_ajax_nonce":"n0nce42"};</script></html>');
        $client = new SourceWordpressClient($this->http);

        $nonce = $client->logIn(new SourceSite(self::HOME), 'admin', 'secret');

        $this->assertSame('n0nce42', $nonce);
        $this->assertTrue($client->hasAdminSession());
        $this->assertSame([
            ['POST', self::HOME.'/wp-login.php'],
            ['POST', self::HOME.'/wp-login.php'],
            ['GET', self::HOME.'/wp-admin/'],
        ], $this->requests());
    }

    public function test_a_base_that_is_not_a_rest_index_has_none(): void
    {
        $this->answer('{"code":"rest_no_route"}', 404);

        $this->assertNull((new SourceWordpressClient($this->http))->restIndex(self::HOME, SourceSite::REST_WP_JSON));
    }

    public function test_a_base_answering_with_something_other_than_json_has_none(): void
    {
        $this->answer('<html>a theme page</html>');

        $this->assertNull((new SourceWordpressClient($this->http))->restIndex(self::HOME, SourceSite::REST_QUERY));
    }

    public function test_a_plugin_check_that_answers_ok_accepts_the_token(): void
    {
        $this->answer('{"migration":null}');
        $client = $this->clientFor();

        $client->assertPluginAcceptsToken('t0ken');

        $this->assertSame(['X-Migrator-Token' => 't0ken'], $this->http->calls[0]['headers']);
    }

    public function test_a_plugin_check_without_a_rest_error_is_plugin_not_found(): void
    {
        $this->answer('<html>Not Found</html>', 404);

        try {
            $this->clientFor()->assertPluginAcceptsToken('t0ken');
            $this->fail('a page that is not the plugin must not pass the token check');
        } catch (SourceCheckFailed $e) {
            $this->assertSame(SourceCheckFailed::PLUGIN_NOT_FOUND, $e->errorType());
        }
    }

    public function test_a_plugin_check_answered_by_a_missing_route_is_plugin_not_found(): void
    {
        $this->answer('{"code":"rest_no_route","message":"No route"}', 404);

        try {
            $this->clientFor()->assertPluginAcceptsToken('t0ken');
            $this->fail('a missing route must not pass the token check');
        } catch (SourceCheckFailed $e) {
            $this->assertSame(SourceCheckFailed::PLUGIN_NOT_FOUND, $e->errorType());
        }
    }

    public function test_an_information_page_without_an_install_link_stops_the_directory_install(): void
    {
        $this->answer('<html><body id="error-page"><div class="wp-die-message">An unexpected error occurred.</div></body></html>');

        try {
            $this->loggedInClient()->installFromDirectory();
            $this->fail('a page without Install Now must stop the install');
        } catch (RuntimeException $e) {
            $this->assertSame('wp-admin on the source site did not offer to install PanelAlpha Migrator from the WordPress plugin directory', $e->getMessage());
        }

        $this->assertSame([['GET', self::HOME.'/wp-admin/plugin-install.php?tab=plugin-information&plugin=panelalpha-migrator']], $this->requests());
    }

    public function test_an_upload_page_without_a_nonce_stops_the_install(): void
    {
        $this->answer('<html><form></form></html>');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not retrieve nonce for plugin upload. Make sure you are logged in.');

        $this->loggedInClient()->installPluginFromZip('/nonexistent/panelalpha-migrator.zip');
    }

    public function test_a_missing_zip_stops_the_install_before_the_upload(): void
    {
        $this->answer('<html><input name="_wpnonce" value="u9"></html>');

        try {
            $this->loggedInClient()->installPluginFromZip('/nonexistent/panelalpha-migrator.zip');
            $this->fail('a missing zip must stop the install');
        } catch (RuntimeException $e) {
            $this->assertSame('Migrator install zip is missing: /nonexistent/panelalpha-migrator.zip', $e->getMessage());
        }

        $this->assertCount(1, $this->http->calls);
    }

    public function test_the_installed_version_is_the_one_wp_admin_shows_for_panelalpha_migrator(): void
    {
        $this->answer('<table><tr data-plugin="panelalpha-migrator/panelalpha-migrator.php"><td><div class="plugin-version-author-uri">Version 1.2.2 | By PanelAlpha</div></td></tr>'
            .'<tr data-plugin="wordpress-migrator/wordpress-migrator.php"><td><div class="plugin-version-author-uri">Version 1.1.4 | By PanelAlpha</div></td></tr></table>');
        $this->answer('<table><tr data-plugin="wordpress-migrator/wordpress-migrator.php"><td><div class="plugin-version-author-uri">Version 1.1.4</div></td></tr></table>');

        $client = $this->loggedInClient();

        $this->assertSame('1.2.2', $client->installedPluginVersion());
        $this->assertNull($client->installedPluginVersion(), 'the retired plugin\'s version is not PanelAlpha Migrator\'s');
    }

    public function test_a_token_the_migrator_page_shows_is_used_without_a_rest_call(): void
    {
        $token = str_repeat('c4', 32);
        $this->answer("<script>\nvar panelalphaMigrator = {\"nonce\":\"n1\",\"token\":\"{$token}\",\"i18n\":{\"error\":\"x\"}};\n</script>");

        $this->assertSame($token, $this->loggedInClient()->migratorToken());
        $this->assertSame([['GET', self::HOME.'/wp-admin/admin.php?page=panelalpha-migrator']], $this->requests());
    }

    public function test_a_migrator_page_without_its_script_data_stops_before_any_rest_call(): void
    {
        $this->answer('<html>Sorry, you are not allowed to access this page.</html>');

        try {
            $this->loggedInClient()->migratorToken();
            $this->fail('a page without the script data must stop');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('shows neither a token nor the REST nonce', $e->getMessage());
        }

        $this->assertCount(1, $this->http->calls);
    }

    public function test_a_token_the_plugin_does_not_make_stops_the_install(): void
    {
        $this->answer("<script>\nvar panelalphaMigrator = {\"nonce\":\"n1\",\"token\":\"\"};\n</script>");
        $this->answer('{"success":true,"token":"short"}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PanelAlpha Migrator on the source site did not make a token');

        $this->loggedInClient()->migratorToken();
    }

    public function test_activating_a_plugin_the_source_does_not_have_fails(): void
    {
        $this->answer('<html></html>');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Plugin "panelalpha-migrator" is not installed on the source site');

        $this->loggedInClient()->activatePlugin();
    }

    public function test_wp_admin_calls_need_a_session(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Source WordPress client is not logged in');

        $this->clientFor()->hasPlugin();
    }

    public function test_transfer_calls_need_a_resolved_site(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Source WordPress site is not resolved');

        (new SourceWordpressClient($this->http))->processBatch('mig_1');
    }

    public function test_a_refused_htaccess_transfer_fails_with_the_plugins_message(): void
    {
        $this->answer('{"success":false,"message":"No .htaccess on the source"}');
        $client = $this->clientFor();
        $client->useSourceToken('t0ken');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No .htaccess on the source');

        $client->transferHtaccess('mig_1');
    }

    public function test_a_refused_htaccess_transfer_without_a_message_says_so(): void
    {
        $this->answer('{"success":false}');
        $client = $this->clientFor();
        $client->useSourceToken('t0ken');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to transfer .htaccess file.');

        $client->transferHtaccess('mig_1');
    }

    public function test_a_plugin_error_without_a_message_is_an_unknown_error(): void
    {
        $this->answer('{"code":"internal"}', 500);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown error from migrator plugin');

        $this->clientFor()->stopMigration('mig_1', 't0ken');
    }

    private function clientFor(): SourceWordpressClient
    {
        $client = new SourceWordpressClient($this->http);
        $client->useSite(new SourceSite(self::HOME));

        return $client;
    }

    private function loggedInClient(): SourceWordpressClient
    {
        $client = $this->clientFor();
        (new \ReflectionProperty(SourceWordpressClient::class, 'adminSession'))->setValue($client, true);

        return $client;
    }

    private function answer(string $body, int $status = 200): void
    {
        $this->http->pushHandler(static fn (): SourceHttpResponse => new SourceHttpResponse($body, $status));
    }

    /** @return list<array{0: string, 1: string}> */
    private function requests(): array
    {
        return array_map(static fn (array $call): array => [$call['method'], $call['url']], $this->http->calls);
    }
}
