<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User;
use App\System\Project\Dind;
use App\System\Project\Dind\AppHealth;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The verdict a health check writes names the services publishing the app's port: the host sample checks those are
 * still running, so an app stopped inside a running account is reported down.
 */
class AppHealthServicesTest extends TestCase
{
    use InMemoryDatabase;

    private string $compose;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        $this->compose = tempnam(sys_get_temp_dir(), 'compose');
        file_put_contents($this->compose, "services:\n  web:\n    image: node\n    ports: ['3000:3000']\n  db:\n    image: mysql\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->compose);
        parent::tearDown();
    }

    public function test_the_verdict_names_the_services_publishing_the_app_port(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'app_port' => 3000]);

        $this->remember(new AppHealth($this->dind($user)));

        $this->assertSame(['web'], User::findByUsername('shop')->getDetails()[AppHealth::DETAIL_SERVICES] ?? null);
    }

    public function test_an_app_with_no_recorded_port_names_no_service(): void
    {
        $user = $this->makeUser('bot', ['template' => 'dind', AppHealth::DETAIL_SERVICES => ['web']]);

        $this->remember(new AppHealth($this->dind($user)));

        $this->assertNull(User::findByUsername('bot')->getDetails()[AppHealth::DETAIL_SERVICES] ?? null);
    }

    private function remember(AppHealth $health): void
    {
        (new \ReflectionMethod($health, 'remember'))->invoke($health, ['healthy' => true, 'ports' => [], 'serving' => 'ok'], false);
    }

    private function dind(User $user): Dind
    {
        $dind = $this->createStub(Dind::class);
        $dind->method('userModel')->willReturn($user);
        $dind->method('username')->willReturn($user->username);
        $dind->method('userAppComposeFileToRun')->willReturn($this->compose);

        return $dind;
    }
}
