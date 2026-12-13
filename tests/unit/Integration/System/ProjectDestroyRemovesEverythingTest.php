<?php

namespace Tests\Integration\System;

use App\Models\DeployHook;
use App\Models\FtpAccount;
use App\Models\MysqlDatabase;
use App\Models\MysqlSsoUser;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\Users;
use App\System\Services\PureFtpd;
use App\System\Services\Webserver;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/** A delete that meets no failure removes the logins, the databases, the owned rows and the project row. */
class ProjectDestroyRemovesEverythingTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    /** @var list<string> */
    private array $calls = [];

    /** @var list<list<string>> */
    private array $hostCommands = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir() . '/pa-destroy-' . bin2hex(random_bytes(4));
    }

    public function test_every_login_database_and_row_of_the_project_goes(): void
    {
        $user = $this->makeUser('shop', ['template' => 'default']);
        FtpAccount::query()->create(['user_id' => $user->id, 'user' => 'shop_ftp', 'directory' => '/']);
        FtpAccount::query()->create(['user_id' => $user->id, 'user' => 'shop_gone', 'directory' => '/']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_app']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_gone']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_u']);
        MysqlSsoUser::query()->create(['user_id' => $user->id, 'username' => 'shop_sso']);

        $this->system()->project($user->refresh())->destroy();

        $this->assertNull(User::findByUsername('shop'));
        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertSame(0, MysqlDatabase::query()->count());
        $this->assertSame(0, MysqlUser::query()->count());
        $this->assertSame(0, MysqlSsoUser::query()->count());
        $this->assertSame([
            'ftp delete shop_ftp',
            'ftp reload',
            'drop database shop_app',
            'drop user shop_u',
            'drop user shop_sso',
            'rebuild domains',
        ], $this->calls);
    }

    public function test_a_project_without_databases_asks_the_database_server_nothing(): void
    {
        $user = $this->makeUser('shop', ['template' => 'default']);

        $this->system()->project($user->refresh())->destroy();

        $this->assertNull(User::findByUsername('shop'));
        $this->assertSame(['rebuild domains'], $this->calls);
    }

    /** The custom maintenance page lives in the engine's directory, not the home, and outlived the deleted project. */
    public function test_the_maintenance_page_of_a_project_in_maintenance_goes_with_it(): void
    {
        $user = $this->makeUser('shop', ['template' => 'default', 'maintenance_enabled' => true, 'maintenance_page_html' => '<html>page</html>']);

        $this->system()->project($user->refresh())->destroy();

        $this->assertNull(User::findByUsername('shop'));
        $removed = array_values(array_filter(
            $this->hostCommands,
            static fn (array $cmd): bool => LocalRoot::action($cmd) === 'files.removeIfExists'
                && str_ends_with((string) (LocalRoot::values($cmd)[0] ?? ''), '/webserver-config/maintenance/shop.html'),
        ));
        $this->assertCount(1, $removed);
    }

    /**
     * A create refused because something on the host already held its name made nothing there: its records go, and the
     * home and project directory that hold the name are left where a delete would have removed them.
     */
    public function test_forgetting_the_records_leaves_what_holds_the_name_on_the_host(): void
    {
        mkdir($this->root . '/engine', 0777, true);
        mkdir($this->root . '/home', 0777, true);
        $user = $this->makeUser('shop', ['template' => 'default']);

        try {
            $this->system()->project($user->refresh())->forgetRecords();

            $this->assertNull(User::findByUsername('shop'));
            $this->assertDirectoryExists($this->root . '/engine');
            $this->assertDirectoryExists($this->root . '/home');
            $this->assertSame(['rebuild domains'], $this->calls);
        } finally {
            rmdir($this->root . '/engine');
            rmdir($this->root . '/home');
            rmdir($this->root);
        }
    }

    public function test_the_webhook_a_hook_registered_at_the_git_provider_is_deleted_there_too(): void
    {
        Http::fake(['api.github.com/*' => Http::response(null, 204)]);
        $user = $this->makeUser('shop', ['template' => 'default']);
        $user->putSiteGit('public_html', [
            'repo_url' => 'https://github.com/octocat/Hello-World.git',
            'branch' => 'main',
            'token' => 'a-provider-token',
        ]);
        $this->registeredHook($user, 'public_html', '7');
        $this->registeredHook($user, 'project', null);

        $this->system()->project($user->refresh())->destroy();

        Http::assertSentCount(1);
        Http::assertSent(static fn (ClientRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.github.com/repos/octocat/Hello-World/hooks/7');
        $this->assertSame(0, DeployHook::query()->count());
        $this->assertNull(User::findByUsername('shop'));
    }

    public function test_a_provider_that_refuses_the_webhook_delete_does_not_stop_the_project_delete(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['message' => 'Forbidden'], 403)]);
        $user = $this->makeUser('shop', ['template' => 'default']);
        $user->putSiteGit('public_html', [
            'repo_url' => 'https://github.com/octocat/Hello-World.git',
            'branch' => 'main',
            'token' => 'a-provider-token',
        ]);
        $this->registeredHook($user, 'public_html', '7');

        $this->system()->project($user->refresh())->destroy();

        $this->assertSame(0, DeployHook::query()->count());
        $this->assertNull(User::findByUsername('shop'));
    }

    private function registeredHook(User $user, string $pathKey, ?string $providerHookId): void
    {
        $hook = new DeployHook([
            'user_id' => $user->id,
            'path_key' => $pathKey,
            'public_id' => DeployHook::newPublicId(),
        ]);
        $hook->setSecret('a-shared-secret-of-some-length');
        $hook->save();
        if ($providerHookId !== null) {
            $hook->rememberRegistration('github', $providerHookId);
        }
    }

    private function system(): System
    {
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('deleteDomainsConfigs', 'deleteDomainsLogsDirs');
        $ftp = Mockery::mock(PureFtpd::class);
        $ftp->shouldReceive('deleteUserIfExists')->andReturnUsing(function (string $name): bool {
            if ($name !== 'shop_ftp') {
                return false;
            }
            $this->calls[] = "ftp delete {$name}";

            return true;
        });
        $ftp->shouldReceive('reload')->andReturnUsing(function (): void {
            $this->calls[] = 'ftp reload';
        });
        $databases = Mockery::mock(Databases::class);
        $databases->shouldReceive('databaseExists')->andReturnUsing(static fn (string $name): bool => $name === 'shop_app');
        $databases->shouldReceive('deleteDatabase')->andReturnUsing(function (string $name): void {
            $this->calls[] = "drop database {$name}";
        });
        $users = Mockery::mock(Users::class);
        $users->shouldReceive('userExists')->andReturnTrue();
        $users->shouldReceive('deleteUser')->andReturnUsing(function (string $name): void {
            $this->calls[] = "drop user {$name}";
        });
        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('databases')->andReturn($databases);
        $mysql->shouldReceive('users')->andReturn($users);

        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('webserver')->andReturn($webserver);
        $system->shouldReceive('ftp')->andReturn($ftp);
        $system->shouldReceive('mysql')->andReturn($mysql);
        $system->shouldReceive('projectDirPath')->andReturn($this->root . '/engine');
        $system->shouldReceive('projectHomeDirPath')->andReturn($this->root . '/home');
        $system->shouldReceive('runProcessOnHost')->andReturn(FakeProcess::of(1));
        $system->shouldReceive('runProcess', 'runProcessWithCallbacks')->andReturnUsing(function (array $cmd): Process {
            $this->calls[] = 'host ' . LocalRoot::action($cmd);

            return FakeProcess::ok();
        });
        $system->shouldReceive('exec')->andReturnUsing(function (array $cmd): string {
            $this->calls[] = 'host ' . LocalRoot::action($cmd);
            $this->hostCommands[] = $cmd;

            return '';
        });
        $system->shouldReceive('rebuildAfterDomainsRemoved')->andReturnUsing(function (): bool {
            $this->calls[] = 'rebuild domains';

            return true;
        });

        return $system;
    }
}
