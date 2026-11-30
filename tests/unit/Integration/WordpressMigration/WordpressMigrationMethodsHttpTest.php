<?php

namespace Tests\Integration\WordpressMigration;

use App\Http\Requests\WordpressMigrationStoreRequest;
use App\Jobs\MigrateWordpress;
use App\Lib\Host\ApiFeatures;
use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration\EngineAddresses;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationTarget;
use App\System\Project\PhpHosting\WordPress\Migration\SourceFetchGuard;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourceProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\TestNetwork;
use Tests\Support\RoutedSourceHttpClient;

/**
 * The method and test API: wp_admin is the only method and always takes the wp-admin login, manual_plugin and
 * source_token are gone, the test creates nothing, source_ip is refused unless public, and no plugin package is handed out.
 */
class WordpressMigrationMethodsHttpTest extends WordpressMigrationTestCase
{
    use WithTargetTables;

    private const TOKEN = 'a3f1c2d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTargetTables();
        $this->withoutMiddleware();
        $this->app->instance(
            WordpressMigrationStoreRequest::SOURCE_RESOLVER,
            static fn (string $host): array => $host === 'example.com' ? [TestNetwork::routable(34)] : [$host],
        );
        $this->app->instance(EngineAddresses::class, new class extends EngineAddresses
        {
            public function ranges(): array
            {
                return [TestNetwork::routable(40)];
            }
        });
    }

    protected function tearDown(): void
    {
        $this->dropTargetTables();
        parent::tearDown();
    }

    public function test_manual_plugin_is_refused_with_the_only_method_named(): void
    {
        Queue::fake();

        foreach (['/api/wordpress/migrations', '/api/wordpress/migrations/test'] as $path) {
            $response = $this->postJson($path, [
                'url' => 'https://example.com',
                'method' => 'manual_plugin',
                'source_token' => self::TOKEN,
            ]);

            $response->assertStatus(422)->assertJsonValidationErrors(['method', 'username', 'password']);
            $this->assertStringContainsString('The only method is wp_admin', (string) $response->json('errors.method.0'));
            $this->assertArrayNotHasKey('source_token', (array) $response->json('errors'));
        }

        $this->assertSame(0, WordpressMigration::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_start_without_the_wp_admin_login_is_refused(): void
    {
        $this->postJson('/api/wordpress/migrations', ['url' => 'https://example.com', 'username' => 'admin'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/wordpress/migrations', ['url' => 'https://example.com', 'password' => 'secret'])
            ->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/wordpress/migrations', ['url' => 'https://example.com', 'username' => 'admin', 'password' => 'secret', 'method' => 'ftp'])
            ->assertStatus(422)->assertJsonValidationErrors('method');

        $this->assertSame(0, WordpressMigration::query()->count());
    }

    public function test_a_wp_admin_start_ignores_a_source_token_and_stores_none(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/wordpress/migrations', [
            'url' => 'https://example.com',
            'method' => 'wp_admin',
            'username' => 'admin',
            'password' => 'secret',
            'source_token' => self::TOKEN,
        ]);

        $response->assertStatus(202)->assertJsonPath('method', 'wp_admin')->assertJsonMissingPath('notices');
        $names = array_column($response->json('steps'), 'name');
        $this->assertContains(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, $names);
        $this->assertNull(WordpressMigration::query()->sole()->secretsForWorker()['source_token']);
        Queue::assertPushed(MigrateWordpress::class, 1);
    }

    public function test_resuming_an_import_stored_with_manual_plugin_answers_409_without_asking_for_a_password(): void
    {
        Queue::fake();
        $migration = WordpressMigration::start('https://example.com', 'admin', 'secret', MigrationTarget::newProject('example.com', null));
        DB::table('wordpress_migrations')->where('id', $migration->id)
            ->update(['method' => 'manual_plugin', 'username' => null, 'password' => null, 'status' => WordpressMigration::STATUS_FAILED]);

        $this->postJson("/api/wordpress/migrations/{$migration->id}/resume", [])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This import was started with method manual_plugin, which this engine no longer runs: cancel it and start a new import');

        $this->assertSame(WordpressMigration::STATUS_FAILED, $migration->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_wp_admin_start_keeps_login_url_and_source_ip(): void
    {
        Queue::fake();

        $this->postJson('/api/wordpress/migrations', [
            'url' => 'https://example.com',
            'login_url' => 'https://example.com/secret-login',
            'username' => 'admin',
            'password' => 'secret',
            'source_ip' => TestNetwork::routable(34),
        ])->assertStatus(202)
            ->assertJsonPath('method', 'wp_admin')
            ->assertJsonPath('login_url', 'https://example.com/secret-login')
            ->assertJsonPath('source_ip', TestNetwork::routable(34));
    }

    public function test_source_ip_that_is_not_public_or_is_the_engines_own_is_refused(): void
    {
        foreach ([TestNetwork::LOOPBACK, TestNetwork::private(5), TestNetwork::container(2), TestNetwork::METADATA, '::1', TestNetwork::routable(40)] as $ip) {
            $this->postJson('/api/wordpress/migrations', [
                'url' => 'https://example.com',
                'username' => 'admin',
                'password' => 'secret',
                'source_ip' => $ip,
            ])->assertStatus(422)->assertJsonValidationErrors('source_ip');
        }

        $this->assertSame(0, WordpressMigration::query()->count());
    }

    public function test_with_source_ip_the_hosts_own_dns_is_not_consulted(): void
    {
        Queue::fake();
        $this->app->instance(WordpressMigrationStoreRequest::SOURCE_RESOLVER, static fn (): array => [TestNetwork::LOOPBACK]);

        $this->postJson('/api/wordpress/migrations', [
            'url' => 'https://example.com',
            'username' => 'admin',
            'password' => 'secret',
        ])->assertStatus(422);
        $this->postJson('/api/wordpress/migrations', [
            'url' => 'https://example.com',
            'username' => 'admin',
            'password' => 'secret',
            'source_ip' => TestNetwork::routable(34),
        ])->assertStatus(202);
    }

    public function test_the_connection_test_refuses_every_internal_source_with_the_same_answer(): void
    {
        $this->app->instance(
            WordpressMigrationStoreRequest::SOURCE_RESOLVER,
            static fn (string $host): array => $host === 'sites-db' ? [TestNetwork::container2(2)] : [$host],
        );

        foreach (['http://'.TestNetwork::container(5).':5000/', 'http://'.TestNetwork::private(1).':8006/', 'http://sites-db:3306/', 'https://'.TestNetwork::routable(40).'/'] as $url) {
            $this->postJson('/api/wordpress/migrations/test', [
                'url' => $url,
                'username' => 'admin',
                'password' => 'secret',
            ])->assertStatus(422)->assertJsonPath('errors.url.0', SourceFetchGuard::REFUSED);
        }
    }

    public function test_the_connection_test_answers_200_and_creates_nothing(): void
    {
        Queue::fake();
        $http = (new RoutedSourceHttpClient)
            ->on('GET', 'https://example.com/wp-login.php', RoutedSourceHttpClient::loginPage('https://example.com', 'https://example.com/wp-login.php'))
            ->on('GET', 'https://example.com/wp-json/', RoutedSourceHttpClient::restIndex('https://example.com'))
            ->on('POST', 'https://example.com/wp-login.php', new SourceHttpResponse('ok', 200))
            ->on('GET', 'https://example.com/wp-admin', new SourceHttpResponse('<html>login</html>', 200));
        $this->app->instance(SourceProbe::class, new SourceProbe(fn () => $http));

        $this->postJson('/api/wordpress/migrations/test', [
            'url' => 'https://example.com',
            'username' => 'admin',
            'password' => 'wrong',
        ])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error_type', 'login_failed');

        $this->postJson('/api/wordpress/migrations/test', ['url' => 'https://example.com'])->assertStatus(422);

        $this->assertSame(0, WordpressMigration::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_engine_says_so_and_hands_out_no_plugin_package(): void
    {
        $this->assertContains('wordpress_migration_directory_plugin', ApiFeatures::ALL);
        $this->assertNull(Route::getRoutes()->getByName('wordpress.migrations.plugin-package.download'));
        $this->assertArrayNotHasKey('api/wordpress/migrations/plugin-package', Route::getRoutes()->getRoutesByMethod()['POST'] ?? []);
    }
}
