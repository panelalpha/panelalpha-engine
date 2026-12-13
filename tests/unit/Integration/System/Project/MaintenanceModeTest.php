<?php

namespace Tests\Integration\System\Project;

use App\Exceptions\ProblemException;
use App\System\Project\MaintenanceMode;
use Tests\Support\InMemoryDatabase;
use Tests\Support\MaintenanceTestSystem;
use Tests\Support\TestNetwork;
use Tests\TestCase;

class MaintenanceModeTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private MaintenanceTestSystem $system;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->root = sys_get_temp_dir().'/pa-maintenance-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->system = new MaintenanceTestSystem($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
        parent::tearDown();
    }

    public function test_enable_writes_the_page_and_the_window_state(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);

        $reloaded = MaintenanceMode::enable($user, [
            'page_html' => '<h1>Back soon</h1>',
            'retry_after_seconds' => 180,
            'bypass_ips' => [TestNetwork::DOCUMENTATION_3, TestNetwork::PRIVATE_10_CIDR],
        ], $this->system);

        $this->assertTrue($reloaded);
        $this->assertTrue($this->system->rebuilt);
        $this->assertTrue(MaintenanceMode::isEnabled($user));
        $this->assertSame('<h1>Back soon</h1>', file_get_contents($this->pagePath('shop')));

        $config = MaintenanceMode::config($user);
        $this->assertTrue($config['enabled']);
        $this->assertSame('<h1>Back soon</h1>', $config['page_html']);
        $this->assertSame(180, $config['retry_after_seconds']);
        $this->assertSame([TestNetwork::DOCUMENTATION_3, TestNetwork::PRIVATE_10_CIDR], $config['bypass_ips']);
        $this->assertTrue($config['has_bypass_cookie']);
        $this->assertNotNull($config['started_at']);
        $this->assertNotNull(MaintenanceMode::cookieValue($user));
    }

    public function test_the_engine_page_is_written_when_none_is_given(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);

        MaintenanceMode::enable($user, [], $this->system);

        $page = (string) file_get_contents($this->pagePath('shop'));
        $this->assertStringContainsString('<h1>Maintenance</h1>', $page);
        $this->assertNull(MaintenanceMode::config($user)['page_html']);
    }

    public function test_the_cookie_stays_until_rotation_and_then_changes(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);

        MaintenanceMode::enable($user, [], $this->system);
        $first = MaintenanceMode::cookieValue($user);

        MaintenanceMode::enable($user, ['retry_after_seconds' => 120], $this->system);
        $this->assertSame($first, MaintenanceMode::cookieValue($user));

        MaintenanceMode::enable($user, ['rotate_bypass_token' => true], $this->system);
        $this->assertNotSame($first, MaintenanceMode::cookieValue($user));
    }

    /** The request rule is `boolean`, which lets 1 and "1" through uncast: compared with `=== true`, they turned it off. */
    public function test_a_one_keeps_maintenance_on_with_its_page(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        MaintenanceMode::enable($user, ['page_html' => '<h1>Back soon</h1>'], $this->system);

        foreach ([1, '1'] as $one) {
            MaintenanceMode::enable($user, ['enabled' => $one], $this->system);

            $this->assertTrue(MaintenanceMode::isEnabled($user), var_export($one, true));
            $this->assertSame('<h1>Back soon</h1>', MaintenanceMode::config($user)['page_html']);
            $this->assertFileExists($this->pagePath('shop'));
        }

        MaintenanceMode::enable($user, ['enabled' => '0'], $this->system);
        $this->assertFalse(MaintenanceMode::isEnabled($user));
    }

    public function test_a_rotation_asked_with_one_issues_a_new_cookie(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        MaintenanceMode::enable($user, [], $this->system);

        foreach ([1, '1'] as $one) {
            $before = MaintenanceMode::cookieValue($user);
            MaintenanceMode::enable($user, ['rotate_bypass_token' => $one], $this->system);

            $this->assertNotSame($before, MaintenanceMode::cookieValue($user), var_export($one, true));
        }
    }

    /**
     * When the reload fails, nginx keeps the block naming the maintenance page, so the window and its page stay
     * until the vhosts are rendered.
     */
    public function test_an_end_whose_reload_fails_keeps_the_window_and_its_page(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        MaintenanceMode::enable($user, ['page_html' => '<h1>Back soon</h1>', 'retry_after_seconds' => 300], $this->system);
        $cookie = MaintenanceMode::cookieValue($user);
        $this->system->reloadFailures = 1;

        try {
            MaintenanceMode::disable($user, $this->system);
            $this->fail('A failed reload was reported as maintenance turned off.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('apachectl', $e->getMessage());
        }

        $user = $user->fresh();
        $this->assertTrue(MaintenanceMode::isEnabled($user));
        $this->assertSame('<h1>Back soon</h1>', file_get_contents($this->pagePath('shop')));
        $this->assertSame(300, MaintenanceMode::config($user)['retry_after_seconds']);
        $this->assertSame($cookie, MaintenanceMode::cookieValue($user));
    }

    public function test_an_enable_whose_reload_fails_leaves_the_project_out_of_maintenance(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->system->reloadFailures = 1;

        try {
            MaintenanceMode::enable($user, ['page_html' => '<h1>Back soon</h1>'], $this->system);
            $this->fail('A failed reload was reported as maintenance turned on.');
        } catch (\RuntimeException) {
        }

        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
        $this->assertFileDoesNotExist($this->pagePath('shop'));
    }

    /** A host-wide render for another project's deploy waits for it: it wrote this project's vhost back without the change. */
    public function test_the_change_is_stored_rendered_and_reloaded_holding_the_vhost_lock(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->makeMainDomain($user, 'shop.example.test');
        $held = [];
        $this->system->onRender = static function () use (&$held): void {
            $held[] = \Tests\Integration\System\Services\Webserver\VhostLockTest::lockState();
        };

        MaintenanceMode::enable($user, [], $this->system);

        $this->assertSame(['held'], $held);
    }

    public function test_disable_removes_the_state_and_the_page(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);

        MaintenanceMode::enable($user, ['page_html' => '<h1>Back</h1>'], $this->system);
        $this->assertFileExists($this->pagePath('shop'));

        $reloaded = MaintenanceMode::disable($user, $this->system);

        $this->assertTrue($reloaded);
        $this->assertFalse(MaintenanceMode::isEnabled($user));
        $this->assertFileDoesNotExist($this->pagePath('shop'));
        $this->assertNull(MaintenanceMode::cookieValue($user));
        $this->assertArrayNotHasKey('maintenance_enabled', $user->getDetails());
    }

    public function test_an_expired_window_is_recognised(): void
    {
        $user = $this->makeUser('shop', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_ends_at' => now()->subMinute()->toIso8601String(),
        ]);
        $future = $this->makeUser('future', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_ends_at' => now()->addHour()->toIso8601String(),
        ]);

        $this->assertTrue(MaintenanceMode::hasExpired($user));
        $this->assertFalse(MaintenanceMode::hasExpired($future));
    }

    /** Changing the page in the minute before the scheduler ends the window keeps the stored end, it does not fail. */
    public function test_an_update_keeps_a_stored_end_that_has_just_passed(): void
    {
        $endsAt = now()->subSeconds(20)->toIso8601String();
        $user = $this->makeUser('shop', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_bypass_version' => 1,
            'maintenance_started_at' => now()->subHour()->toIso8601String(),
            'maintenance_ends_at' => $endsAt,
        ]);

        MaintenanceMode::enable($user, ['retry_after_seconds' => 120], $this->system);

        $this->assertSame($endsAt, MaintenanceMode::config($user)['ends_at']);
        $this->assertSame(120, MaintenanceMode::config($user)['retry_after_seconds']);
    }

    /** The scheduler read the project before an extension landed: the stored window is what decides. */
    public function test_an_extended_window_is_not_ended_by_a_stale_read(): void
    {
        $user = $this->makeUser('shop', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_ends_at' => now()->subMinute()->toIso8601String(),
        ]);
        $stale = $user->fresh();
        $user->setDetails(['maintenance_ends_at' => now()->addHour()->toIso8601String()]);
        $user->save();

        $this->assertFalse(MaintenanceMode::endIfExpired($stale, $this->system));
        $this->assertTrue(MaintenanceMode::isEnabled($user->fresh()));
        $this->assertFalse($this->system->rebuilt);
    }

    public function test_another_front_refuses_to_turn_maintenance_on(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->system->webserver = 'apache';

        try {
            MaintenanceMode::enable($user, [], $this->system);
            $this->fail('An unsupported front accepted maintenance mode.');
        } catch (ProblemException $e) {
            $this->assertSame(ProblemException::STATUS_CONFLICT, $e->status);
        }

        $this->assertFalse(MaintenanceMode::isEnabled($user));
        $this->assertFalse($this->system->rebuilt);
    }

    public function test_only_the_projects_own_vhosts_are_rendered(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->makeMainDomain($user, 'shop.example.test');
        $other = $this->makeUser('other', ['template' => 'dind']);
        $this->makeMainDomain($other, 'other.example.test');

        MaintenanceMode::enable($user, [], $this->system);

        $this->assertSame(['shop.example.test'], $this->system->renderedDomains);
    }

    /** Behind a customer's edge server the internal nginx-proxy still routes a Docker project, so it can answer 503. */
    public function test_behind_an_edge_server_a_docker_project_can_go_into_maintenance(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->system->webserver = 'apache';
        $this->system->edge = true;

        MaintenanceMode::enable($user, [], $this->system);

        $this->assertTrue(MaintenanceMode::isEnabled($user));
        $this->assertTrue($this->system->rebuilt);
    }

    /** The edge server serves a PHP site itself: nginx-proxy never sees its visitors. */
    public function test_behind_an_edge_server_a_php_site_is_refused(): void
    {
        $user = $this->makeUser('shop', ['template' => 'wordpress']);
        $this->system->webserver = 'apache';
        $this->system->edge = true;

        try {
            MaintenanceMode::enable($user, [], $this->system);
            $this->fail('A PHP site behind an edge server accepted maintenance mode.');
        } catch (ProblemException $e) {
            $this->assertSame(ProblemException::STATUS_CONFLICT, $e->status);
            $this->assertStringContainsString('serves this PHP site itself', $e->getMessage());
        }

        $this->assertFalse(MaintenanceMode::isEnabled($user));
        $this->assertFalse($this->system->rebuilt);
    }

    public function test_a_bypass_address_may_not_cover_every_visitor(): void
    {
        $this->assertFalse(MaintenanceMode::isBypassAddress(TestNetwork::ANY_CIDR));
        $this->assertFalse(MaintenanceMode::isBypassAddress('::/0'));
        $this->assertFalse(MaintenanceMode::isBypassAddress('not-an-address'));
        $this->assertTrue(MaintenanceMode::isBypassAddress(TestNetwork::DOCUMENTATION_3.'/32'));
        $this->assertTrue(MaintenanceMode::isBypassAddress(TestNetwork::PRIVATE_10_CIDR));
    }

    public function test_template_variables_are_empty_when_maintenance_is_off(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);

        $this->assertNull(MaintenanceMode::templateVars($user, 'shop.example.test'));

        MaintenanceMode::enable($user, ['bypass_ips' => [TestNetwork::DOCUMENTATION_3]], $this->system);
        $one = MaintenanceMode::templateVars($user, 'shop.example.test');
        $two = MaintenanceMode::templateVars($user, 'other.example.test');

        $this->assertSame('/maintenance/shop.html', $one['page']);
        $this->assertNotNull($one['cookie']);
        $this->assertNotSame($one['geo_var'], $two['geo_var']);
    }

    private function pagePath(string $username): string
    {
        return $this->root.'/webserver-config/maintenance/'.$username.'.html';
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
