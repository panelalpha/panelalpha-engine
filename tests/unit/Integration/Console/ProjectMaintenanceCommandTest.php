<?php

namespace Tests\Integration\Console;

use App\System;
use App\System\Project\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\InMemoryDatabase;
use Tests\Support\MaintenanceTestSystem;
use Tests\Support\TestNetwork;
use Tests\TestCase;

class ProjectMaintenanceCommandTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private MaintenanceTestSystem $system;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->root = sys_get_temp_dir().'/pa-maintenance-cli-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->system = new MaintenanceTestSystem($this->root);
        $this->app->instance(System::class, $this->system);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
        parent::tearDown();
    }

    public function test_on_sets_the_window_and_prints_the_bypass_cookie(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);

        $exit = Artisan::call('project:maintenance', [
            'project' => 'shop',
            'action' => 'on',
            '--force' => true,
            '--retry-after' => '120',
            '--bypass-ip' => [TestNetwork::DOCUMENTATION_3],
        ]);

        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString("Maintenance mode enabled for 'shop'.", $output);
        $this->assertStringContainsString('Bypass cookie:', $output);

        $config = MaintenanceMode::config($user->fresh());
        $this->assertTrue($config['enabled']);
        $this->assertSame(120, $config['retry_after_seconds']);
        $this->assertSame([TestNetwork::DOCUMENTATION_3], $config['bypass_ips']);
    }

    public function test_status_and_off_print_plain_lines(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        Artisan::call('project:maintenance', ['project' => 'shop', 'action' => 'on', '--force' => true]);

        Artisan::call('project:maintenance', ['project' => 'shop', 'action' => 'status']);
        $this->assertStringContainsString('Maintenance: on', Artisan::output());

        $exit = Artisan::call('project:maintenance', ['project' => 'shop', 'action' => 'off', '--force' => true]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Maintenance mode disabled for 'shop'.", Artisan::output());
        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
    }

    public function test_a_page_file_is_read_into_the_static_page(): void
    {
        $this->makeUser('shop', ['template' => 'dind']);
        $page = $this->root.'/custom.html';
        file_put_contents($page, '<h1>Custom maintenance</h1>');

        Artisan::call('project:maintenance', [
            'project' => 'shop',
            'action' => 'on',
            '--force' => true,
            '--page' => $page,
        ]);

        $this->assertSame(
            '<h1>Custom maintenance</h1>',
            file_get_contents($this->root.'/webserver-config/maintenance/shop.html')
        );
    }

    public function test_an_unknown_project_or_action_fails_with_a_plain_line(): void
    {
        $exit = Artisan::call('project:maintenance', ['project' => 'nosuch', 'action' => 'on']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("No such project: 'nosuch'", Artisan::output());

        $this->makeUser('shop', ['template' => 'dind']);
        $exit = Artisan::call('project:maintenance', ['project' => 'shop', 'action' => 'maybe']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Action must be status, on or off.', Artisan::output());
    }

    public function test_bad_options_fail_with_a_plain_line_and_leave_maintenance_off(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $cases = [
            ['--retry-after' => 'soon'],
            ['--page' => $this->root.'/missing.html'],
            ['--bypass-ip' => [TestNetwork::ANY_CIDR]],
            ['--bypass-ip' => [TestNetwork::DOCUMENTATION_3.'; return 200']],
        ];

        foreach ($cases as $options) {
            $exit = Artisan::call('project:maintenance', ['project' => 'shop', 'action' => 'on', '--force' => true] + $options);

            $this->assertSame(1, $exit, json_encode($options));
            $this->assertSame(1, substr_count(trim(Artisan::output()), "\n") + 1, json_encode($options));
            $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()), json_encode($options));
        }
        $this->assertFalse($this->system->rebuilt);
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
