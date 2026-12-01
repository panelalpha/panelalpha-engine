<?php

namespace Tests\Support;

use App\Http\Middleware\Authenticate;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\ProvisionEnvironment;
use App\Lib\Project\SystemProvisionEnvironment;
use App\Models\BackupContainer;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Project\EmptyTarget;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Integration\System\Project\Backup\FakeStorage;

/**
 * The API over a backup store held in memory, `shared` with the prefix `engines`: a MySQL server that records, a host
 * that provisions nothing, and a queue that keeps what was pushed.
 */
trait InMemoryBackupStore
{
    use InMemoryDatabase;

    private FakeStorage $store;

    private BackupContainer $container;

    private RecordingMysql $mysql;

    private function bootBackupStore(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->bootInMemoryDatabase();
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->store = new FakeStorage;
        $this->app->instance(StoredBackups::class, new StoredBackups(fn (): FakeStorage => $this->store));
        $this->container = BackupContainer::query()->create(['name' => 'shared', 'driver' => 'local', 'location' => '/srv/backups', 'credentials' => ['prefix' => 'engines']]);
        $this->mysql = new RecordingMysql;
        $this->app->instance(System::class, new class($this->mysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        });
        $this->app->instance(ProvisionEnvironment::class, new class(new SystemProvisionEnvironment) implements ProvisionEnvironment
        {
            public function __construct(private readonly ProvisionEnvironment $host) {}

            public function usernameRowExists(string $username): bool
            {
                return $this->host->usernameRowExists($username);
            }

            public function usernameAvailableOnHost(string $username): bool
            {
                return $this->host->usernameAvailableOnHost($username);
            }

            public function usernameHolders(string $username): array
            {
                return $this->host->usernameHolders($username);
            }

            public function templates(): array
            {
                return ['default', 'dind'];
            }

            public function domainOrAliasExists(string $domain): bool
            {
                return $this->host->domainOrAliasExists($domain);
            }

            public function freeDedicatedIpExists(int $family): bool
            {
                return $this->host->freeDedicatedIpExists($family);
            }
        });
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild
        {
            protected function lockQueue(DeployLogPaths $paths)
            {
                return fopen('php://memory', 'r');
            }
        });
        $this->app->instance(EmptyTarget::class, new EmptyTarget(fn (): bool => true));
    }

    private function shutBackupStore(): void
    {
        LocalRoot::answerByBroker();
        Setting::clearRuntimeSettings();
    }

    /** @param  array<string, mixed>  $details */
    private function container(string $username, array $details = []): User
    {
        $user = $this->makeUser($username, ['template' => 'dind', 'mysql_prefix' => $username.'_', ...$details]);
        $this->makeMainDomain($user, $user->domain);

        return $user;
    }

    private function assertProblem(TestResponse $response, int $status, string $field, string $code): void
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', $field);
        $response->assertJsonPath('problems.0.code', $code);
    }
}
