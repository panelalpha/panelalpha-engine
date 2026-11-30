<?php

namespace Tests\Unit\WordpressMigration;

use App\System\Project\PhpHosting\WordPress\Migration\SourceAccess;
use App\System\Project\PhpHosting\WordPress\Migration\SourceCheckFailed;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourceProbe;
use App\System\Project\PhpHosting\WordPress\Migration\SourceProbeCheck;
use App\System\Project\PhpHosting\WordPress\Migration\SourceSite;
use App\System\Project\PhpHosting\WordPress\Migration\TargetChoice;
use PHPUnit\Framework\TestCase;
use Tests\Support\RoutedSourceHttpClient;

/**
 * The connection test answers ok with what it found, or the error_type of the
 * failure, and runs its extra checks only once the source has been found.
 */
class WordpressMigrationProbeTest extends TestCase
{
    public function test_a_wp_admin_source_answers_ok_with_url_login_url_rest_mode_and_version(): void
    {
        $answer = (new SourceProbe(fn () => $this->wordpress(), []))->run($this->wpAdmin('secret'));

        $this->assertSame([
            'ok' => true,
            'url' => 'https://example.com',
            'login_url' => 'https://example.com/wp-login.php',
            'rest_mode' => SourceSite::REST_WP_JSON,
            'wordpress_version' => '6.6.2',
        ], $answer);
    }

    public function test_a_wrong_password_answers_login_failed(): void
    {
        $http = $this->wordpress()->on('GET', 'https://example.com/wp-admin', new SourceHttpResponse('<html>login</html>', 200));

        $answer = (new SourceProbe(fn () => $http, []))->run($this->wpAdmin('wrong'));

        $this->assertFalse($answer['ok']);
        $this->assertSame(SourceCheckFailed::LOGIN_FAILED, $answer['error_type']);
        $this->assertNotSame('', $answer['message']);
    }

    public function test_a_certificate_failure_answers_tls(): void
    {
        $http = (new RoutedSourceHttpClient())
            ->on('GET', 'https://example.com/wp-login.php', SourceCheckFailed::tls('SSL certificate problem: self-signed certificate'))
            ->on('GET', 'https://example.com', SourceCheckFailed::tls('SSL certificate problem: self-signed certificate'));

        $answer = (new SourceProbe(fn () => $http, []))->run($this->wpAdmin('secret'));

        $this->assertSame(['ok' => false, 'error_type' => 'tls', 'message' => 'SSL certificate problem: self-signed certificate'], $answer);
    }

    public function test_a_source_with_only_the_retired_plugin_answers_plugin_outdated_once_logged_in(): void
    {
        $http = $this->wordpress(['wp/v2', 'wp-migrator/v1']);

        $answer = (new SourceProbe(fn () => $http, []))->run($this->wpAdmin('secret'));

        $this->assertFalse($answer['ok']);
        $this->assertSame(SourceCheckFailed::PLUGIN_OUTDATED, $answer['error_type']);
        $this->assertStringContainsString('the engine installs PanelAlpha Migrator itself', $answer['message']);
        $this->assertSame(0, $http->count('GET', 'https://example.com/wp-json/wp-migrator/v1/info'), 'the retired plugin is not asked anything');
        foreach ($http->calls as $call) {
            $this->assertNotSame('https://example.com/wp-admin/admin-ajax.php', $call['url'], 'nothing is changed on the source');
        }
    }

    public function test_a_wrong_password_on_a_source_with_the_retired_plugin_still_answers_login_failed(): void
    {
        $http = $this->wordpress(['wp/v2', 'wp-migrator/v1'])->on('GET', 'https://example.com/wp-admin', new SourceHttpResponse('<html>login</html>', 200));

        $answer = (new SourceProbe(fn () => $http, []))->run($this->wpAdmin('wrong'));

        $this->assertSame(SourceCheckFailed::LOGIN_FAILED, $answer['error_type']);
    }

    public function test_a_source_with_panelalpha_migrator_next_to_the_retired_plugin_answers_ok(): void
    {
        $answer = (new SourceProbe(fn () => $this->wordpress(['wp/v2', 'wp-migrator/v1', 'panelalpha-migrator/v1']), []))->run($this->wpAdmin('secret'));

        $this->assertTrue($answer['ok']);
    }

    public function test_extra_checks_add_fields_or_refuse_with_their_own_error_type(): void
    {
        $adds = new class implements SourceProbeCheck {
            public function check(SourceAccess $access, SourceSite $site, TargetChoice $choice): array
            {
                return ['domain' => parse_url($site->url, PHP_URL_HOST)];
            }
        };
        $refuses = new class implements SourceProbeCheck {
            public function check(SourceAccess $access, SourceSite $site, TargetChoice $choice): array
            {
                throw new SourceCheckFailed('domain_taken', 'example.com already belongs to a project');
            }
        };

        $added = (new SourceProbe(fn () => $this->wordpress(), [$adds]))->run($this->wpAdmin('secret'));
        $refused = (new SourceProbe(fn () => $this->wordpress(), [$adds, $refuses]))->run($this->wpAdmin('secret'));

        $this->assertSame('example.com', $added['domain']);
        $this->assertSame(['ok' => false, 'error_type' => 'domain_taken', 'message' => 'example.com already belongs to a project'], $refused);
    }

    /**
     * @param  list<string>  $namespaces
     */
    private function wordpress(array $namespaces = ['wp/v2']): RoutedSourceHttpClient
    {
        return (new RoutedSourceHttpClient())
            ->on('GET', 'https://example.com/wp-login.php', RoutedSourceHttpClient::loginPage('https://example.com', 'https://example.com/wp-login.php'))
            ->on('GET', 'https://example.com/wp-json/', RoutedSourceHttpClient::restIndex('https://example.com', $namespaces))
            ->on('POST', 'https://example.com/wp-login.php', new SourceHttpResponse('ok', 200))
            ->on('GET', 'https://example.com/wp-admin', RoutedSourceHttpClient::admin())
            ->on('GET', 'https://example.com/', new SourceHttpResponse('<html><head><meta name="generator" content="WordPress 6.6.2" /></head></html>', 200));
    }

    private function wpAdmin(string $password): SourceAccess
    {
        return new SourceAccess(url: 'https://example.com', username: 'admin', password: $password);
    }
}
