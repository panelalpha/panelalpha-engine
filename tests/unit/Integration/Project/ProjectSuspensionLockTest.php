<?php

namespace Tests\Integration\Project;

use App\Exceptions\ProjectBusyException;
use App\Lib\Project\ProjectSuspension;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A cache lock file root wrote through the operator CLI (`project:suspension:reapply`) cannot be opened by the engine,
 * so the cache cannot hold the suspension lock; a file lock of the project holds it instead.
 */
class ProjectSuspensionLockTest extends TestCase
{
    use InMemoryDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->dir = sys_get_temp_dir().'/pa-suspension-lock-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['projects.suspension_lock_dir' => $this->dir, 'projects.suspension_lock_wait_seconds' => 0]);
        $this->makeUser('alice');
        $broken = \Mockery::mock(Lock::class);
        $broken->shouldReceive('block')->andThrow(new \ErrorException('fopen(/var/www/html/storage/framework/cache/data/a6/e6/x): Failed to open stream: Permission denied'));
        $broken->shouldNotReceive('release');
        Cache::shouldReceive('lock')->andReturn($broken);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_a_cache_that_cannot_hold_the_lock_hands_it_to_a_file_lock(): void
    {
        $alice = User::findByUsernameOrFail('alice');
        $file = ProjectSuspension::lockFile($alice);

        $whileHeld = app(ProjectSuspension::class)->exclusively($alice, static fn (): bool => self::takeable($file));

        $this->assertFalse($whileHeld, 'another suspend could take the lock while this one held it');
        $this->assertTrue(self::takeable($file), 'released once the change is done');
    }

    public function test_a_file_lock_held_by_another_suspend_refuses_this_one(): void
    {
        $alice = User::findByUsernameOrFail('alice');
        touch(ProjectSuspension::lockFile($alice));
        $other = fopen(ProjectSuspension::lockFile($alice), 'r');
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));

        try {
            app(ProjectSuspension::class)->exclusively($alice, static fn (): bool => true);
            $this->fail('the suspend ran while another one held the lock');
        } catch (ProjectBusyException $e) {
            $this->assertStringContainsString('another suspend or unsuspend', $e->getMessage());
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    private static function takeable(string $file): bool
    {
        $handle = fopen($file, 'r');
        $taken = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return $taken;
    }
}
