<?php

namespace Tests\Integration\WordpressMigration;

use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationTarget;
use App\System\Project\PhpHosting\WordPress\Migration\SourceCheckFailed;
use App\System\Project\PhpHosting\WordPress\Migration\SourceConnection;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourceSite;
use App\System\Project\PhpHosting\WordPress\Migration\Steps\RemoteSyncStep;
use App\System\Project\PhpHosting\WordPress\Migration\Steps\ResolveSourceStep;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\RoutedSourceHttpClient;

/**
 * One job run finds the source once, stores what it found, and logs into
 * wp-admin at most once. The transfer sends the source token on every call.
 */
class WordpressMigrationSourceConnectionTest extends WordpressMigrationTestCase
{
    private const TOKEN = 'a3f1c2d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private const REMOTE_SYNC = 'https://example.com/wp-json/panelalpha-migrator/v1/remote-sync';

    public function test_the_engine_installs_the_source_plugin_after_resolving_the_source(): void
    {
        $steps = Migration::stepNames();

        $this->assertSame(WordpressMigration::STEP_RESOLVE_SOURCE, $steps[0]);
        $this->assertContains(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, $steps);
        $this->assertNotContains('verify_source_plugin', $steps);
        $this->assertSame([WordpressMigration::METHOD_WP_ADMIN], WordpressMigration::METHODS);
    }

    public function test_resolve_stores_the_home_login_url_and_rest_mode_and_the_run_logs_in_once(): void
    {
        $http = $this->wordpressAt('https://example.com', 'https://example.com/secret-login')
            ->on('POST', self::REMOTE_SYNC, new SourceHttpResponse('{"success":true,"migration_id":"m1"}', 200));
        $source = new SourceConnection(fn () => $http);
        $migration = WordpressMigration::start(
            sourceUrl: 'https://example.com/secret-login',
            username: 'admin',
            password: 'secret',
            target: MigrationTarget::newProject('example.com', null),
            loginUrl: 'https://example.com/secret-login',
        );
        $migration->storeMigratorToken('dest-token');
        $migration->storeSourceToken(self::TOKEN);

        (new ResolveSourceStep($source))->run($migration);
        $source->admin($migration);
        (new RemoteSyncStep($source))->run($migration->fresh());

        $migration->refresh();
        $this->assertSame('https://example.com', $migration->source_url);
        $this->assertSame('https://example.com/secret-login', $migration->login_url);
        $this->assertSame(SourceSite::REST_WP_JSON, $migration->rest_mode);
        $this->assertSame('m1', $migration->plugin_migration_id);
        $this->assertSame(1, $http->count('POST', 'https://example.com/secret-login'));
    }

    public function test_a_later_run_reads_the_stored_site_and_logs_in_only_for_wp_admin_work(): void
    {
        $http = (new RoutedSourceHttpClient())
            ->requiringToken(self::TOKEN)
            ->on('POST', 'https://example.com/secret-login', new SourceHttpResponse('ok', 200))
            ->on('GET', 'https://example.com/wp-admin', RoutedSourceHttpClient::admin())
            ->on('POST', self::REMOTE_SYNC, new SourceHttpResponse('{"success":true,"migration_id":"m2"}', 200));
        $migration = $this->resolvedWpAdminMigration();
        $source = new SourceConnection(fn () => $http);

        (new RemoteSyncStep($source))->run($migration);
        $this->assertSame(0, $http->count('POST', 'https://example.com/secret-login'));

        $source->admin($migration);
        $source->admin($migration);
        $this->assertSame(1, $http->count('POST', 'https://example.com/secret-login'));
        $this->assertSame(0, $http->count('GET', 'https://example.com/secret-login'));
    }

    public function test_resolve_refuses_a_source_that_serves_only_the_retired_plugin(): void
    {
        $http = $this->wordpressAt('https://example.com', 'https://example.com/wp-login.php', ['wp/v2', 'wp-migrator/v1']);
        $migration = $this->wpAdminMigration();

        try {
            (new ResolveSourceStep(new SourceConnection(fn () => $http)))->run($migration);
            $this->fail('a source with only the retired plugin must be refused');
        } catch (SourceCheckFailed $e) {
            $this->assertSame(SourceCheckFailed::PLUGIN_OUTDATED, $e->errorType());
        }

        $this->assertNull($migration->fresh()->rest_mode, 'nothing is stored for a refused source');
        $this->assertSame(1, $http->count('POST', 'https://example.com/wp-login.php'), 'refused after the login, so a wrong password reads as login_failed');
    }

    public function test_a_source_with_panelalpha_migrator_next_to_the_retired_plugin_resolves(): void
    {
        $http = $this->wordpressAt('https://example.com', 'https://example.com/wp-login.php', ['wp/v2', 'wp-migrator/v1', 'panelalpha-migrator/v1']);
        $migration = $this->wpAdminMigration();

        (new ResolveSourceStep(new SourceConnection(fn () => $http)))->run($migration);

        $this->assertSame(SourceSite::REST_WP_JSON, $migration->fresh()->rest_mode);
    }

    public function test_every_transfer_call_sends_the_source_token(): void
    {
        $http = (new RoutedSourceHttpClient())
            ->requiringToken(self::TOKEN)
            ->on('POST', self::REMOTE_SYNC, new SourceHttpResponse('{"success":true,"migration_id":"m3"}', 200))
            ->on('GET', 'https://example.com/wp-json/panelalpha-migrator/v1/remote-sync/status/m3', new SourceHttpResponse('{"success":true,"status":{"status":"completed"}}', 200));
        $migration = $this->resolvedWpAdminMigration();
        $source = new SourceConnection(fn () => $http);

        (new RemoteSyncStep($source))->run($migration);
        $source->transfer($migration->fresh())->migrationStatus('m3');

        $this->assertSame('m3', $migration->fresh()->plugin_migration_id);
        $this->assertCount(2, $http->calls);
        foreach ($http->calls as $call) {
            $this->assertSame(self::TOKEN, $call['headers']['X-Migrator-Token'] ?? null);
        }
    }

    public function test_an_import_stored_with_manual_plugin_can_only_be_cancelled(): void
    {
        $migration = $this->wpAdminMigration();
        DB::table('wordpress_migrations')->where('id', $migration->id)->update(['method' => 'manual_plugin', 'password' => null, 'status' => WordpressMigration::STATUS_FAILED]);
        $migration->refresh();

        $this->assertNull($migration->missingSourceSecret(), 'no password is asked for an import that cannot resume');
        try {
            $migration->resume('secret');
            $this->fail('an import stored with manual_plugin must not resume');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('method manual_plugin, which this engine no longer runs: cancel it', $e->getMessage());
        }
        $this->assertSame(WordpressMigration::STATUS_FAILED, $migration->fresh()->status);
        $this->assertSame('manual_plugin', $migration->fresh()->toStatusArray()['method']);
    }

    public function test_the_source_token_the_import_read_is_kept_encrypted_and_never_shown(): void
    {
        $migration = $this->resolvedWpAdminMigration();

        $raw = DB::table('wordpress_migrations')->where('id', $migration->id)->value('source_token');
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertSame(self::TOKEN, $migration->fresh()->secretsForWorker()['source_token']);

        $status = $migration->fresh()->toStatusArray();
        $this->assertSame(WordpressMigration::METHOD_WP_ADMIN, $status['method']);
        $this->assertArrayNotHasKey('notices', $status);
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($status));

        $migration->clearSecrets();
        $this->assertNull($migration->fresh()->source_token);
    }

    private function resolvedWpAdminMigration(): WordpressMigration
    {
        $migration = WordpressMigration::start(
            sourceUrl: 'https://example.com',
            username: 'admin',
            password: 'secret',
            target: MigrationTarget::newProject('example.com', null),
        );
        $migration->storeMigratorToken('dest-token');
        $migration->storeSourceToken(self::TOKEN);
        $migration->storeResolvedSource('https://example.com', 'https://example.com/secret-login', SourceSite::REST_WP_JSON);

        return $migration->fresh();
    }

    private function wpAdminMigration(): WordpressMigration
    {
        return WordpressMigration::start(
            sourceUrl: 'https://example.com',
            username: 'admin',
            password: 'secret',
            target: MigrationTarget::newProject('example.com', null),
        );
    }

    /**
     * @param  list<string>  $namespaces
     */
    private function wordpressAt(string $home, string $loginUrl, array $namespaces = ['wp/v2']): RoutedSourceHttpClient
    {
        return (new RoutedSourceHttpClient())
            ->requiringToken(self::TOKEN)
            ->on('GET', $loginUrl, RoutedSourceHttpClient::loginPage($home, $loginUrl))
            ->on('GET', $home . '/wp-json/', RoutedSourceHttpClient::restIndex($home, $namespaces))
            ->on('POST', $loginUrl, new SourceHttpResponse('ok', 200))
            ->on('GET', $home . '/wp-admin', RoutedSourceHttpClient::admin());
    }
}
