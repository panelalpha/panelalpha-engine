<?php

namespace Tests\Integration\System\Project\Backup\Manifest;

use App\Models\Backup as BackupRecord;
use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System\Project;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\Project\Backup\Manifest\PgsqlSection;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The manifest's `pgsql` section: the project's PostgreSQL databases and what each user holds, never a password. */
class PgsqlSectionTest extends TestCase
{
    use InMemoryDatabase;

    private FakePgsqlServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->server = new FakePgsqlServer;
    }

    public function test_it_names_the_databases_and_what_each_user_holds_on_them(): void
    {
        $user = $this->makeUser('alice', ['mysql_prefix' => 'alice_']);
        PgsqlDatabase::create(['user_id' => $user->id, 'database' => 'alice_app']);
        PgsqlDatabase::create(['user_id' => $user->id, 'database' => 'alice_logs']);
        PgsqlUser::create(['user_id' => $user->id, 'user' => 'alice_web']);
        PgsqlUser::create(['user_id' => $user->id, 'user' => 'alice_ro']);
        $this->server->databases = ['alice_app' => true, 'alice_logs' => true];
        $this->server->roles = ['alice_web' => ['login' => true, 'password' => 'SCRAM-SHA-256$4096:secret']];
        $this->server->members['alice_app:owner']['alice_web'] = true;
        $this->server->defaultTablePrivileges['alice_logs']['alice_ro'] = ['SELECT'];

        $pgsql = (new PgsqlSection)->describe($this->project($user));

        $this->assertSame([
            'databases' => ['alice_app', 'alice_logs'],
            'users' => [
                ['name' => 'alice_web', 'grants' => ['alice_app' => 'ALL PRIVILEGES']],
                ['name' => 'alice_ro', 'grants' => ['alice_logs' => 'SELECT']],
            ],
        ], $pgsql);
        $this->assertStringNotContainsString('SCRAM', (string) json_encode($pgsql));
    }

    public function test_a_project_without_postgresql_asks_the_server_nothing(): void
    {
        $user = $this->makeUser('alice', ['mysql_prefix' => 'alice_']);
        PgsqlUser::create(['user_id' => $user->id, 'user' => 'alice_web']);

        $this->assertSame(['databases' => [], 'users' => [['name' => 'alice_web', 'grants' => []]]], (new PgsqlSection)->describe($this->project($user)));
        $this->assertSame([], $this->server->statements);
    }

    public function test_the_manifest_carries_it(): void
    {
        $sections = (new \ReflectionProperty(BackupManifest::class, 'sections'))->getValue(
            BackupManifest::of($this->project($this->makeUser('alice')), new BackupRecord),
        );

        $this->assertContains('pgsql', array_map(static fn ($section): string => $section->name(), $sections));
    }

    private function project(User $user): Project
    {
        return new Project($this->server->system(), $user);
    }
}
