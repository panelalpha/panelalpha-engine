<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\IpAssigned;
use App\Models\IpSubnet;
use App\Models\User;
use App\System;
use App\System\Network;
use Tests\Support\FakeIpHost;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `POST /ip/assign` sent while the project is deleted answers as the delete leaves the project, never 500, and leaves
 * neither a row nor the address on the host interface behind.
 */
class IpAssignDuringProjectDeleteTest extends TestCase
{
    use InMemoryDatabase;

    private FakeIpHost $host;

    private IpSubnet $subnet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        foreach (['defaultIpv4Route', 'defaultIpv6Route'] as $property) {
            (new \ReflectionProperty(Network::class, $property))->setValue(null, null);
        }
        $this->host = new FakeIpHost;
        $this->app->instance(System::class, $this->host);
        $this->subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
    }

    public function test_an_address_is_not_assigned_to_a_project_being_deleted(): void
    {
        $name = 'ipdel'.bin2hex(random_bytes(4));
        $this->beforeApplicationDestroyed(static fn () => DeployLogger::deleteUserLogs($name));
        $user = $this->makeUser($name);
        $delete = DeployLock::acquireFor($name, DeployLock::HOLDER_DELETE);

        try {
            $this->assign($user)
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
        } finally {
            $delete->release();
        }

        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertSame([], $this->host->interface, 'nothing was put on the host');
    }

    public function test_a_project_deleted_while_its_address_is_added_leaves_neither_row_nor_address(): void
    {
        $user = $this->makeUser('alice');
        $this->deleteAfter($user, ['ip', 'addr', 'add']);

        $this->assign($user)
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'project_busy');

        $this->assertNull(User::findByUsername('alice'));
        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertSame([], $this->host->interface, 'the address is not left on the host');
    }

    public function test_a_project_deleted_after_its_address_was_read_back_is_refused_and_the_address_taken_off(): void
    {
        $user = $this->makeUser('alice');
        $this->deleteAfter($user, ['ip', 'addr', 'show']);

        $this->assign($user)
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'project_busy');

        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertSame([], $this->host->interface, 'the address is not left on the host');
    }

    public function test_the_assigned_list_answers_for_a_row_whose_project_is_gone(): void
    {
        IpAssigned::create(['user_id' => 999, 'ip_subnet_id' => $this->subnet->id, 'ip_address' => TestNetwork::public3(3)]);

        $this->getJson('/api/ip/assigned')
            ->assertStatus(200)
            ->assertJsonPath('data.0.ip_address', TestNetwork::public3(3))
            ->assertJsonPath('data.0.username', null);
    }

    /**
     * The delete of the project runs right after the host has answered the first command that starts with $prefix,
     * as a parallel `DELETE /projects/{name}` would.
     *
     * @param  list<string>  $prefix
     */
    private function deleteAfter(User $user, array $prefix): void
    {
        $done = false;
        $this->host->afterRun = function (array $argv) use ($user, $prefix, &$done): void {
            if ($done || array_slice($argv, 0, count($prefix)) !== $prefix) {
                return;
            }
            $done = true;
            $this->host->project($user)->deleteAccountRow($user->fresh() ?? $user);
        };
    }

    private function assign(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $this->subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ]);
    }
}
