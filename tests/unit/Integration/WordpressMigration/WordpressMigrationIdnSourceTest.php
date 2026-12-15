<?php

namespace Tests\Integration\WordpressMigration;

use App\Http\Requests\WordpressMigrationStoreRequest;
use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationStarter;
use App\System\Project\PhpHosting\WordPress\Migration\SourceAccess;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourceProbe;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RoutedSourceHttpClient;
use Tests\Support\TestNetwork;

/**
 * A source on an internationalised domain is reached the way a browser reaches it, in punycode: DNS has records for
 * `xn--bcher-kva.de`, not for `bücher.de`, so the Unicode form was refused as a host that did not resolve.
 */
class WordpressMigrationIdnSourceTest extends ImportTargetTestCase
{
    private const PUNYCODE_HOME = 'https://xn--bcher-kva.de';

    /** @var list<string> */
    private array $resolved = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware();
        Queue::fake();
        $this->app->instance(
            WordpressMigrationStoreRequest::SOURCE_RESOLVER,
            function (string $host): array {
                $this->resolved[] = $host;

                return $host === 'xn--bcher-kva.de' ? [TestNetwork::routable(34)] : [];
            },
        );
    }

    public function test_the_connection_test_probes_an_idn_host_in_punycode(): void
    {
        $probed = [];
        $this->app->instance(SourceProbe::class, new SourceProbe(function (SourceAccess $access) use (&$probed) {
            $probed[] = $access->url;

            return $this->wordpressAt(self::PUNYCODE_HOME);
        }));

        $this->postJson('/api/wordpress/migrations/test', $this->body(['url' => 'https://bücher.de']))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('domain', 'xn--bcher-kva.de');

        $this->assertSame([self::PUNYCODE_HOME], array_values(array_unique($probed)));
        $this->assertSame(['xn--bcher-kva.de'], array_values(array_unique($this->resolved)));
    }

    public function test_a_start_stores_the_source_and_login_url_in_punycode(): void
    {
        $this->postJson('/api/wordpress/migrations', $this->body([
            'url' => 'https://BÜCHER.de/blog',
            'login_url' => 'https://bücher.de/geheim',
        ]))->assertStatus(202);

        $migration = WordpressMigration::query()->sole();
        $this->assertSame(self::PUNYCODE_HOME.'/blog', $migration->source_url);
        $this->assertSame(self::PUNYCODE_HOME.'/geheim', $migration->login_url);
        $this->assertSame(['xn--bcher-kva.de'], array_values(array_unique($this->resolved)));
    }

    public function test_wordpress_migrate_converts_the_host_the_same_way(): void
    {
        $migration = app(MigrationStarter::class)->startFromInput($this->body(['url' => 'https://bücher.de/']));

        $this->assertSame(self::PUNYCODE_HOME.'/', $migration->source_url);
    }

    public function test_an_ascii_url_is_left_as_written(): void
    {
        $this->postJson('/api/wordpress/migrations', $this->body(['url' => self::PUNYCODE_HOME.'/shop']))->assertStatus(202);

        $this->assertSame(self::PUNYCODE_HOME.'/shop', WordpressMigration::query()->sole()->source_url);
    }

    private function wordpressAt(string $home): RoutedSourceHttpClient
    {
        return (new RoutedSourceHttpClient())
            ->on('GET', $home.'/wp-login.php', RoutedSourceHttpClient::loginPage($home, $home.'/wp-login.php'))
            ->on('GET', $home.'/wp-json/', RoutedSourceHttpClient::restIndex($home))
            ->on('POST', $home.'/wp-login.php', new SourceHttpResponse('ok', 200))
            ->on('GET', $home.'/wp-admin', RoutedSourceHttpClient::admin());
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function body(array $overrides = []): array
    {
        return $overrides + ['url' => self::PUNYCODE_HOME, 'username' => 'admin', 'password' => 'secret'];
    }
}
