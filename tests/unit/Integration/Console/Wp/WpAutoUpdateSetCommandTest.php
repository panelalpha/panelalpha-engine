<?php

namespace Tests\Integration\Console\Wp;

use App\System\Services\Webserver;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/** `wordpress:auto-update:set` with --plugin / --theme SLUG=on|off, checked by the same rules as the API body. */
class WpAutoUpdateSetCommandTest extends TestCase
{
    use InMemoryDatabase;

    private const ROOT = '--path=/home/shop/shop.test/public_html';

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $main = $this->makeMainDomain($this->makeUser('shop', ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1001], 'shop.test'), 'shop.test');
        $main->setDetails(['php_version' => '8.3']);
        $main->save();
        $this->broker->answer('account-container.exec', (string) json_encode([['name' => 'akismet', 'status' => 'disabled'], ['name' => 'hello', 'status' => 'enabled']]), match: ['plugin', 'auto-updates', 'status']);
        $this->broker->answer('account-container.exec', (string) json_encode([['name' => 'astra', 'status' => 'enabled']]), match: ['theme', 'auto-updates', 'status']);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_single_plugins_and_themes_are_set(): void
    {
        $this->artisan('wordpress:auto-update:set', ['username' => 'shop', '--plugin' => ['akismet=on', 'hello=off'], '--theme' => ['astra=off']])
            ->expectsOutputToContain('"akismet": "on"')
            ->assertExitCode(0);

        $writes = array_values(array_filter($this->wpCalls(), static fn (array $call): bool => $call[2] !== 'status'));
        $this->assertSame([
            ['plugin', 'auto-updates', 'enable', 'akismet', self::ROOT],
            ['plugin', 'auto-updates', 'disable', 'hello', self::ROOT],
            ['theme', 'auto-updates', 'disable', 'astra', self::ROOT],
        ], $writes);
    }

    public function test_the_type_arguments_still_set_every_item(): void
    {
        $this->artisan('wordpress:auto-update:set', ['username' => 'shop', 'core' => 'minor', 'plugins' => 'on', 'themes' => 'off'])
            ->assertExitCode(0);

        $this->assertContains(['plugin', 'auto-updates', 'enable', '--all', self::ROOT], $this->wpCalls());
        $this->assertContains(['theme', 'auto-updates', 'disable', '--all', self::ROOT], $this->wpCalls());
    }

    public function test_refusals_run_no_wp_cli(): void
    {
        $this->artisan('wordpress:auto-update:set', ['username' => 'shop', '--plugin' => ['akismet']])
            ->expectsOutput('--plugin expects SLUG=on|off, got: akismet')
            ->assertExitCode(1);
        $this->artisan('wordpress:auto-update:set', ['username' => 'shop', '--plugin' => ['--all=on']])
            ->expectsOutputToContain("'--all' in plugin_items is not a slug")
            ->assertExitCode(1);
        $this->artisan('wordpress:auto-update:set', ['username' => 'shop', 'core' => 'on', 'plugins' => 'on', '--plugin' => ['akismet=off']])
            ->expectsOutputToContain('plugin items field prohibits plugins')
            ->assertExitCode(1);
        $this->assertSame([], $this->wpCalls());

        $this->artisan('wordpress:auto-update:set', ['username' => 'shop', '--theme' => ['gone=on']])
            ->expectsOutput("No theme 'gone' is installed.")
            ->assertExitCode(1);
        $this->assertSame([['theme', 'auto-updates', 'status', '--all', '--format=json', self::ROOT]], $this->wpCalls());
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
