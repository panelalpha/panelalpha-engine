<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Host\ApiFeatures;
use App\System\Services\Webserver;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * PUT /projects/{project}/wp/auto-update with plugin_items / theme_items: one WP-CLI call per state with the slugs
 * named, every other item left as it is, and refusals before anything is written.
 */
class WpAutoUpdateItemsHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const ROOT = '--path=/home/shop/shop.test/public_html';

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $main = $this->makeMainDomain($this->makeUser('shop', ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1001], 'shop.test'), 'shop.test');
        $main->setDetails(['php_version' => '8.3']);
        $main->save();
        $this->statuses('plugin', ['akismet' => 'disabled', 'hello' => 'disabled', 'woocommerce' => 'enabled']);
        $this->statuses('theme', ['twentytwentyfive' => 'enabled', 'astra' => 'enabled']);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_one_plugin_is_enabled_and_the_others_are_left_as_they_are(): void
    {
        $this->send(['plugin_items' => ['akismet' => 'on']])
            ->assertOk()
            ->assertExactJson(['data' => ['plugin_items' => ['akismet' => 'on']]]);

        $this->assertSame([
            ['plugin', 'auto-updates', 'status', '--all', '--format=json', self::ROOT],
            ['plugin', 'auto-updates', 'enable', 'akismet', self::ROOT],
        ], $this->wpCalls());
    }

    public function test_each_state_is_one_call_with_all_its_slugs(): void
    {
        $this->send(['plugin_items' => ['akismet' => 'on', 'woocommerce' => 'off', 'hello' => 'on'], 'themes' => 'on'])
            ->assertOk()
            ->assertExactJson(['data' => ['themes' => 'on', 'plugin_items' => ['akismet' => 'on', 'woocommerce' => 'off', 'hello' => 'on']]]);

        $writes = array_values(array_filter($this->wpCalls(), static fn (array $call): bool => $call[2] !== 'status'));
        $this->assertSame([
            ['theme', 'auto-updates', 'enable', '--all', self::ROOT],
            ['plugin', 'auto-updates', 'enable', 'akismet', 'hello', self::ROOT],
            ['plugin', 'auto-updates', 'disable', 'woocommerce', self::ROOT],
        ], $writes);
    }

    public function test_an_item_already_enabled_is_a_success(): void
    {
        $this->wp(['plugin', 'auto-updates', 'enable'], '', 1, "Warning: Auto-updates already enabled for plugin woocommerce.\nError: No plugins auto-updates enabled.");

        $this->send(['plugin_items' => ['woocommerce' => 'on']])
            ->assertOk()
            ->assertExactJson(['data' => ['plugin_items' => ['woocommerce' => 'on']]]);

        $this->assertSame(['plugin', 'auto-updates', 'status', '--all', '--format=json', self::ROOT], $this->lastWp(), 'read back after the non-zero exit');
    }

    public function test_an_item_that_did_not_get_its_state_is_a_422_with_the_wp_cli_error(): void
    {
        $this->wp(['plugin', 'auto-updates', 'enable'], '', 1, 'Error: Could not enable akismet.');

        $this->send(['plugin_items' => ['akismet' => 'on']])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Error: Could not enable akismet.']);
    }

    public function test_one_theme_is_disabled(): void
    {
        $this->send(['theme_items' => ['astra' => 'off']])
            ->assertOk()
            ->assertExactJson(['data' => ['theme_items' => ['astra' => 'off']]]);

        $this->assertSent(['theme', 'auto-updates', 'disable', 'astra']);
    }

    public function test_an_option_looking_key_is_refused_before_wp_cli_runs(): void
    {
        foreach (['--all', '--exec=system("id");', '-v'] as $key) {
            $this->assertRefused($this->send(['plugin_items' => [$key => 'on']]), 'plugin_items', 'plugin_items_option_like');
        }
        $this->assertRefused($this->send(['theme_items' => ['astra child' => 'off']]), 'theme_items', 'theme_items_invalid_slug');
        $this->assertRefused($this->send(['theme_items' => ['astra*' => 'off']]), 'theme_items', 'theme_items_invalid_slug');

        $this->assertSame([], $this->wpCalls());
    }

    public function test_a_state_other_than_on_or_off_is_refused(): void
    {
        $this->assertRefused($this->send(['plugin_items' => ['akismet' => 'enabled']]), 'plugin_items.akismet', 'plugin_items_invalid_state');
        $this->assertRefused($this->send(['plugin_items' => ['my.plugin' => true]]), 'plugin_items.my.plugin', 'plugin_items_invalid_state');
        $this->assertRefused($this->send(['plugin_items' => 'akismet']), 'plugin_items', 'plugin_items_array');

        $this->assertSame([], $this->wpCalls());
    }

    public function test_a_slug_that_is_not_installed_is_refused_and_nothing_is_written(): void
    {
        $response = $this->send(['core' => 'on', 'plugin_items' => ['akismet' => 'on', 'nope' => 'on'], 'theme_items' => ['gone' => 'off']]);

        $response->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'plugin_items.nope')
            ->assertJsonPath('problems.0.code', 'plugin_not_installed')
            ->assertJsonPath('problems.1.field', 'theme_items.gone')
            ->assertJsonPath('problems.1.code', 'theme_not_installed');
        foreach ($this->wpCalls() as $call) {
            $this->assertSame('status', $call[2], 'only the reads ran');
        }
    }

    public function test_a_type_set_whole_and_item_by_item_is_refused(): void
    {
        $this->assertRefused($this->send(['plugins' => 'on', 'plugin_items' => ['akismet' => 'off']]), 'plugin_items', 'plugin_items_prohibits');
        $this->assertRefused($this->send(['themes' => 'off', 'theme_items' => ['astra' => 'on']]), 'theme_items', 'theme_items_prohibits');

        $this->assertSame([], $this->wpCalls());
    }

    public function test_the_maps_count_as_a_field_and_are_capped(): void
    {
        $this->send([])->assertUnprocessable();
        $this->send(['plugin_items' => []])->assertUnprocessable();

        $many = array_fill_keys(array_map(static fn (int $i): string => "p{$i}", range(1, 101)), 'on');
        $this->assertRefused($this->send(['plugin_items' => $many]), 'plugin_items', 'plugin_items_max');
    }

    public function test_the_engine_says_it_sets_single_items(): void
    {
        $this->assertContains('wp_auto_update_items', ApiFeatures::ALL);
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): TestResponse
    {
        return $this->putJson('/api/projects/shop/wp/auto-update', $body);
    }

    private function assertRefused(TestResponse $response, string $field, string $code): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('problems.0.field', $field)
            ->assertJsonPath('problems.0.code', $code);
    }

    /** @param array<string, string> $items */
    private function statuses(string $type, array $items): void
    {
        $rows = [];
        foreach ($items as $name => $status) {
            $rows[] = ['name' => $name, 'status' => $status];
        }
        $this->wp([$type, 'auto-updates', 'status'], (string) json_encode($rows));
    }

    /** @param list<string> $args */
    private function wp(array $args, string $stdout, int $exit = 0, string $stderr = ''): void
    {
        $this->broker->answer('account-container.exec', $stdout, $exit, $stderr, $args);
    }

    /** @param list<string> $args */
    private function assertSent(array $args): void
    {
        $this->assertSame([...$args, self::ROOT], $this->lastWp());
    }

    /** @return list<string> */
    private function lastWp(): array
    {
        $calls = $this->wpCalls();

        return end($calls) ?: [];
    }

    /** @return list<list<string>> */
    private function wpCalls(): array
    {
        $calls = [];
        foreach ($this->broker->valuesOf('account-container.exec') as $values) {
            $at = array_search('/opt/wp-cli.phar', $values, true);
            if ($at !== false) {
                // After the phar and the engine's three --exec: the mend, the rewrites and WP-CLI's own deprecations.
                $calls[] = array_slice($values, $at + 4);
            }
        }

        return $calls;
    }
}
