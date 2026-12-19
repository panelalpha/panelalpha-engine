<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Limits\CreateLock;
use App\Lib\Project\ProjectDeleter;
use App\Models\SftpAccount;
use App\Models\User;
use App\System;
use App\System\Services\Sftp;
use ArrayObject;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * An SFTP account change racing a project delete: one sent once the delete holds the project is refused before it
 * writes, and the delete waits for one already writing before it removes anything, so no login is written back for
 * an account being removed.
 */
class SftpAccountDuringProjectDeleteTest extends TestCase
{
    use InMemoryDatabase;

    private ArrayObject $events;

    private string $name;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->events = new ArrayObject;
        $events = $this->events;
        $this->app->instance(System::class, new class($events) extends System
        {
            public function __construct(private ArrayObject $events) {}

            public function sftp(): Sftp
            {
                return new class($this, $this->events) extends Sftp
                {
                    public function __construct(System $system, private ArrayObject $events)
                    {
                        parent::__construct($system);
                    }

                    public function rebuildSftpAccounts(): void
                    {
                        $this->events->append('rebuild');
                    }

                    public function applyLogins(string $config): void
                    {
                        $this->events->append('apply');
                    }

                    public function killSessions(array $logins): int
                    {
                        $this->events->append('kill '.implode(',', $logins));

                        return 0;
                    }
                };
            }
        });
        $this->name = 'sftpdel'.bin2hex(random_bytes(3));
        $this->user = $this->makeUser($this->name, ['sftp_accounts_limit' => 5]);
        SftpAccount::query()->create(['user_id' => $this->user->id, 'username' => $this->name.'_deploy', 'auth_method' => 'password', 'password' => 'old-hash']);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->name);
        parent::tearDown();
    }

    public function test_a_change_sent_while_the_project_is_being_deleted_is_refused_and_writes_nothing(): void
    {
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);

        try {
            $this->postJson("/api/projects/{$this->name}/sftp-accounts", ['sftp_username' => 'late', 'auth_method' => 'password', 'password' => 'secret-pass-1'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
            $this->putJson("/api/projects/{$this->name}/sftp-accounts/deploy", ['auth_method' => 'password', 'password' => 'new-secret-1'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
            $this->deleteJson("/api/projects/{$this->name}/sftp-accounts/deploy")
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
        } finally {
            $delete->release();
        }

        $this->assertSame([$this->name.'_deploy'], SftpAccount::query()->pluck('username')->all());
        $this->assertSame('old-hash', SftpAccount::query()->value('password'));
        $this->assertSame([], $this->events->getArrayCopy());
    }

    /** The logins are rebuilt before the lock is let go, so a delete waiting for it rebuilds after them. */
    public function test_a_create_rebuilds_the_logins_while_it_holds_the_lock(): void
    {
        $held = new ArrayObject;
        $key = CreateLock::key($this->user, 'sftp_accounts');
        $this->app->instance(System::class, new class($held, $key) extends System
        {
            public function __construct(private ArrayObject $held, private string $key) {}

            public function sftp(): Sftp
            {
                return new class($this, $this->held, $this->key) extends Sftp
                {
                    public function __construct(System $system, private ArrayObject $held, private string $key)
                    {
                        parent::__construct($system);
                    }

                    public function rebuildSftpAccounts(): void
                    {
                        $free = Cache::lock($this->key, 1);
                        $this->held->append(! $free->get());
                        $free->release();
                    }
                };
            }
        });

        $this->postJson("/api/projects/{$this->name}/sftp-accounts", ['sftp_username' => 'second', 'auth_method' => 'password', 'password' => 'secret-pass-1'])
            ->assertSuccessful();

        $this->assertSame([true], $held->getArrayCopy());
    }

    /** A delete waits for a change still writing, and one that does not finish in time refuses it before anything is removed. */
    public function test_a_delete_does_not_remove_the_logins_while_a_change_is_writing(): void
    {
        $writing = Cache::lock(CreateLock::key($this->user, 'sftp_accounts'), CreateLock::SECONDS);
        $this->assertTrue($writing->get());

        try {
            app(ProjectDeleter::class)->delete($this->user);
            $this->fail('the project was deleted while an SFTP change was writing');
        } catch (ProjectBusyException $e) {
            $this->assertSame(['code' => ProjectBusyException::CODE], $e->problem());
        } finally {
            $writing->release();
        }

        $this->assertTrue(User::query()->whereKey($this->user->id)->exists());
        $this->assertSame([$this->name.'_deploy'], SftpAccount::query()->pluck('username')->all());
        $this->assertSame([], $this->events->getArrayCopy());
        $this->assertNull(DeployLock::heldBy($this->name));
    }

    /** The delete removes the logins without taking the SFTP lock again: it waited for it before removing anything. */
    public function test_the_delete_removes_the_logins_and_rebuilds_them(): void
    {
        $writing = Cache::lock(CreateLock::key($this->user, 'sftp_accounts'), CreateLock::SECONDS);
        $this->assertTrue($writing->get());

        try {
            (new \ReflectionMethod(System\Project::class, 'deleteSftpLogins'))->invoke($this->user->project(), $this->user);
        } finally {
            $writing->release();
        }

        $this->assertSame([], SftpAccount::query()->pluck('username')->all());
        $this->assertSame(['kill '.$this->name.'_deploy', 'apply'], $this->events->getArrayCopy());
    }
}
