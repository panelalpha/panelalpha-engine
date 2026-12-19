<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Lib\Host\ApiFeatures;
use App\Models\FtpAccount;
use App\Models\SftpAccount;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project\FileLogins;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The FTP and SFTP logins the API answers for: a suspend turns them off and an unsuspend on, as `file-logins/disable`
 * and `enable` do for a project that keeps running (the panel's archive).
 */
class ProjectFileLoginsHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const HASH = '$6$salt$storedhash';

    private FileLoginsSystem $system;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);

        $alice = $this->makeUser('alice', ['UID' => 1001, 'GID' => 1001, 'template' => 'default']);
        SftpAccount::create(['user_id' => $alice->id, 'username' => 'alice_sftp', 'auth_method' => 'password', 'password' => self::HASH]);
        FtpAccount::create(['user_id' => $alice->id, 'user' => 'ftp@alice.test', 'directory' => '/']);

        $this->system = new FileLoginsSystem();
        $this->app->instance(System::class, $this->system);
    }

    public function test_a_suspend_locks_the_ftp_and_sftp_logins_and_an_unsuspend_unlocks_them(): void
    {
        $this->putJson('/api/projects/alice/suspend')
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('file_logins', 'off');
        $this->assertLocked(true);

        $this->system->commands = [];
        $this->putJson('/api/projects/alice/unsuspend')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('file_logins', 'on');
        $this->assertLocked(false);
    }

    public function test_file_logins_go_off_and_on_while_the_project_keeps_running(): void
    {
        $this->putJson('/api/projects/alice/file-logins/disable')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('file_logins', 'off');
        $this->assertLocked(true);

        // Repeating it is safe: a caller that did not hear the answer sends it again.
        $this->putJson('/api/projects/alice/file-logins/disable')->assertOk()->assertJsonPath('file_logins', 'off');

        $this->system->commands = [];
        $this->putJson('/api/projects/alice/file-logins/enable')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('file_logins', 'on');
        $this->assertLocked(false);
    }

    /** An archived client's suspended service: the unarchive turns the logins on, the unsuspend brings them back. */
    public function test_logins_turned_on_while_suspended_come_back_only_with_the_unsuspend(): void
    {
        $this->putJson('/api/projects/alice/suspend')->assertOk();
        $this->putJson('/api/projects/alice/file-logins/disable')->assertOk()->assertJsonPath('file_logins', 'off');

        $this->system->commands = [];
        $this->putJson('/api/projects/alice/file-logins/enable')->assertOk()->assertJsonPath('file_logins', 'off');
        $this->assertLocked(true);

        $this->system->commands = [];
        $this->putJson('/api/projects/alice/unsuspend')->assertOk()->assertJsonPath('file_logins', 'on');
        $this->assertLocked(false);
    }

    /** Logins switched off stay off through a suspend and an unsuspend. */
    public function test_an_unsuspend_does_not_bring_back_logins_that_were_turned_off(): void
    {
        $this->putJson('/api/projects/alice/file-logins/disable')->assertOk();
        $this->putJson('/api/projects/alice/suspend')->assertOk();

        $this->system->commands = [];
        $this->putJson('/api/projects/alice/unsuspend')->assertOk()->assertJsonPath('file_logins', 'off');
        $this->assertLocked(true);
    }

    /** A service that cannot be reached must not leave the caller believing the logins are off. */
    public function test_a_service_that_cannot_be_reached_answers_503_and_the_same_request_finishes_it(): void
    {
        $failing = new class extends FileLoginsSystem
        {
            public bool $ftpDown = true;

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if ($this->ftpDown && is_array($cmd) && in_array('compose.ftpLockLogins', $cmd, true)) {
                    $this->commands[] = $cmd;

                    return FakeProcess::failed('service "ftp" is not running');
                }

                return parent::runProcess($cmd, $env, $timeout);
            }
        };
        $this->app->instance(System::class, $failing);
        $this->system = $failing;

        $this->putJson('/api/projects/alice/suspend')
            ->assertStatus(503)
            ->assertJsonPath('file_logins', 'off');
        $this->assertSame('suspended', User::findByUsername('alice')?->status);

        $failing->ftpDown = false;
        $failing->commands = [];
        $this->putJson('/api/projects/alice/suspend')->assertOk()->assertJsonPath('file_logins', 'off');
        $this->assertLocked(true);
    }

    /**
     * A disable and an enable sent together each saved the switch and then applied it, so the one saved last could be
     * applied first: the API answered off while the SFTP login still worked. A switch waits for the one running.
     */
    public function test_a_switch_sent_while_another_runs_waits_for_it_and_changes_nothing_when_it_times_out(): void
    {
        config(['limits.create_lock_wait_seconds' => 0]);
        $alice = User::findByUsername('alice');
        $running = Cache::lock(FileLogins::lockKey($alice), 30);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/projects/alice/file-logins/disable')
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', FileLogins::BUSY);
        } finally {
            $running->release();
        }

        $this->assertFalse(FileLogins::switchedOff(User::findByUsername('alice')));
        $this->assertNull($this->system->loginsConf);
        $this->assertSame([], $this->system->commands);

        $this->putJson('/api/projects/alice/file-logins/disable')->assertOk()->assertJsonPath('file_logins', 'off');
        $this->assertLocked(true);
    }

    public function test_a_project_scoped_token_may_not_turn_its_own_file_logins_on_or_off(): void
    {
        $scoped = TokenAbilities::fromList(TokenAbilities::build(api: true, mcp: true, projects: ['alice']));
        $unscoped = TokenAbilities::fromList(TokenAbilities::build(api: true, mcp: true));

        foreach (['PUT /projects/{username}/file-logins/disable', 'PUT /projects/{username}/file-logins/enable'] as $operation) {
            $this->assertFalse($scoped->mayCallOperatorRoute($operation), $operation);
            $this->assertTrue($unscoped->mayCallOperatorRoute($operation), $operation);
        }
    }

    /** A panel talks to older engines too: it asks for the switch only where `system/info` lists it. */
    public function test_the_engine_lists_the_file_logins_switch_among_its_features(): void
    {
        $this->assertContains('project_file_logins', ApiFeatures::ALL);
    }

    private function assertLocked(bool $locked): void
    {
        $services = Privileged::engineServices($this->system->composeFilePath());
        $home = $this->system->projectHomeDirPath('alice');
        $this->assertSame('alice_sftp:'.($locked ? '!' : '').self::HASH.":1001:1001:{$home}:\n", $this->system->loginsConf);
        $this->assertContains($services->ftpLockLogins($locked, ['ftp@alice.test']), $this->system->commands);
        $ended = [$services->sftpKillSessions(['alice_sftp']), $services->ftpKillSessions(1001)];
        foreach ($ended as $command) {
            $locked
                ? $this->assertContains($command, $this->system->commands, 'an open session keeps uploading')
                : $this->assertNotContains($command, $this->system->commands);
        }
    }
}
