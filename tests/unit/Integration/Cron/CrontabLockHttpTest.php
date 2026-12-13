<?php

namespace Tests\Integration\Cron;

use App\Exceptions\ProblemException;
use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System\Project\CrontabLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A cron create, update or delete reads the whole crontab and writes it back, so each change waits for the one before
 * it, and one that cannot get its turn is refused instead of overwriting it.
 */
class CrontabLockHttpTest extends TestCase
{
    private const JOB = [
        'command' => 'echo par',
        'minute' => '50',
        'hour' => '2',
        'day_of_month' => '*',
        'month' => '*',
        'day_of_week' => '*',
    ];

    private Lock $held;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cron.crontab_lock_wait_seconds' => 0,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        (require base_path('database/migrations/2014_10_12_000000_create_users_table.php'))->up();
        $this->withoutMiddleware(Authenticate::class);

        $user = new User;
        $user->username = 'alice';
        $user->domain = 'alice.test';
        $user->password = 'secret';
        $user->setDetails(['template' => 'default']);
        $user->save();

        $this->held = Cache::lock(CrontabLock::key('alice'), 60);
        $this->assertTrue($this->held->get());
    }

    protected function tearDown(): void
    {
        $this->held->forceRelease();
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_a_create_while_another_change_holds_the_crontab_is_refused(): void
    {
        $this->postJson('/api/projects/alice/cron-jobs', self::JOB)
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'crontab_busy');
    }

    public function test_an_update_and_a_delete_wait_for_the_crontab_too(): void
    {
        $this->putJson('/api/projects/alice/cron-jobs/abc', self::JOB)
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'crontab_busy');
        $this->deleteJson('/api/projects/alice/cron-jobs/abc')
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'crontab_busy');
    }

    /** A rebuild's render wrote the crontab back from its own read, over a create that landed meanwhile. */
    public function test_a_rewrite_of_the_crontab_waits_for_it_too(): void
    {
        try {
            User::findByUsernameOrFail('alice')->project()->cron()->rewrite();
            $this->fail('the rewrite ran while another change held the crontab');
        } catch (ProblemException $e) {
            $this->assertSame('crontab_busy', $e->problems[0]['code']);
        }
    }

    public function test_the_lock_is_per_project_and_in_any_letter_case(): void
    {
        $this->assertSame(CrontabLock::key('alice'), CrontabLock::key('ALICE'));
        $this->assertNotSame(CrontabLock::key('alice'), CrontabLock::key('bob'));
    }

    public function test_once_the_crontab_is_free_a_job_another_delete_removed_is_not_found(): void
    {
        $this->held->forceRelease();

        $this->deleteJson('/api/projects/alice/cron-jobs/abc')->assertNotFound();
        $this->assertTrue(Cache::lock(CrontabLock::key('alice'), 60)->get(), 'the lock was not released');
    }
}
