<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\System;
use App\System\Project\MaintenanceMode;
use Illuminate\Support\Facades\Auth;
use Tests\Support\InMemoryDatabase;
use Tests\Support\MaintenanceTestSystem;
use Tests\Support\TestNetwork;
use Tests\TestCase;

class ProjectMaintenanceHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private MaintenanceTestSystem $system;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);

        $this->root = sys_get_temp_dir().'/pa-maintenance-http-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->system = new MaintenanceTestSystem($this->root);
        $this->app->instance(System::class, $this->system);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_project_starts_with_maintenance_off(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        $this->getJson("/api/projects/{$user->username}/maintenance")
            ->assertStatus(200)
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.has_bypass_cookie', false);
    }

    public function test_put_turns_maintenance_on_and_returns_the_bypass_cookie(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        $response = $this->putJson("/api/projects/{$user->username}/maintenance", [
            'page_html' => '<h1>Back soon</h1>',
            'retry_after_seconds' => 180,
            'bypass_ips' => [TestNetwork::DOCUMENTATION_3],
            'ends_at' => now()->addHour()->toIso8601String(),
        ])->assertStatus(200);

        $response
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.page_html', '<h1>Back soon</h1>')
            ->assertJsonPath('data.retry_after_seconds', 180)
            ->assertJsonPath('data.bypass_ips.0', TestNetwork::DOCUMENTATION_3)
            ->assertJsonPath('reload_pending', false)
            ->assertJsonStructure(['data', 'bypass_cookie', 'bypass_url', 'reload_pending']);

        $this->assertSame('<h1>Back soon</h1>', file_get_contents($this->pagePath('shop')));
        $this->assertTrue($this->system->rebuilt);

        $this->getJson("/api/projects/{$user->username}/maintenance")
            ->assertStatus(200)
            ->assertJsonPath('data.enabled', true);
    }

    public function test_delete_turns_maintenance_off(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        $this->putJson("/api/projects/{$user->username}/maintenance", ['page_html' => '<h1>Back</h1>'])
            ->assertStatus(200);
        $this->assertFileExists($this->pagePath('shop'));

        $this->deleteJson("/api/projects/{$user->username}/maintenance")
            ->assertStatus(200)
            ->assertJsonPath('data.enabled', false);

        $this->assertFileDoesNotExist($this->pagePath('shop'));
    }

    public function test_a_bypass_range_that_admits_everyone_is_refused(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        $this->putJson("/api/projects/{$user->username}/maintenance", ['bypass_ips' => [TestNetwork::ANY_CIDR]])
            ->assertStatus(422);

        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
    }

    public function test_an_oversize_page_is_refused(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        $this->putJson("/api/projects/{$user->username}/maintenance", [
            'page_html' => str_repeat('a', MaintenanceMode::MAX_PAGE_BYTES + 1),
        ])->assertStatus(422);

        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
    }

    public function test_an_ends_at_in_the_past_is_refused(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        $this->putJson("/api/projects/{$user->username}/maintenance", [
            'ends_at' => now()->subMinute()->toIso8601String(),
        ])->assertStatus(422);

        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
    }

    public function test_another_front_answers_409(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->actingAsToken();

        foreach (['apache', 'litespeed', 'openlitespeed', 'nginx'] as $webserver) {
            $this->system->webserver = $webserver;

            $this->putJson("/api/projects/{$user->username}/maintenance", [])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'unsupported_webserver');
        }

        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
        $this->assertFileDoesNotExist($this->pagePath($user->username));
        $this->assertFalse($this->system->rebuilt);
    }

    public function test_a_project_scoped_token_may_toggle_its_own_maintenance(): void
    {
        $own = $this->makeUser('shop', ['template' => 'dind']);
        $other = $this->makeUser('other', ['template' => 'dind']);
        $this->actingAsToken(['shop']);

        $this->putJson("/api/projects/{$own->username}/maintenance", [])->assertStatus(200);
        $this->putJson("/api/projects/{$other->username}/maintenance", [])->assertStatus(403);
    }

    private function pagePath(string $username): string
    {
        return $this->root.'/webserver-config/maintenance/'.$username.'.html';
    }

    /**
     * @param  list<string>|null  $projects
     */
    private function actingAsToken(?array $projects = null): void
    {
        $token = new PersonalAccessToken;
        $token->forceFill([
            'id' => 933412,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'api',
            'token' => hash('sha256', 'g1183-maintenance-api'),
            'abilities' => TokenAbilities::build(api: true, mcp: true, projects: $projects),
        ]);

        $admin = new Admin(['name' => 'root']);
        $admin->id = 1;
        $admin->withAccessToken($token);

        Auth::guard('api')->setUser($admin);
        Auth::setUser($admin);
        request()->setUserResolver(fn () => $admin);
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
