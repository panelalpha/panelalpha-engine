<?php

namespace Tests\Unit\Deploy\CacheManager;

use App\Lib\Deploy\CacheManager\CacheRegistryLock;
use App\Lib\Deploy\Dind\DindImageStore;
use PHPUnit\Framework\TestCase;

/**
 * A garbage-collect waits for the pushes holding the lock shared, but not for ever: on a busy host the pushes overlap
 * continuously, and the weekly prewarm waiting on them held its schedule mutex with it.
 */
class CacheRegistryLockTest extends TestCase
{
    /** @var resource|null */
    private $push = null;

    protected function tearDown(): void
    {
        if (is_resource($this->push)) {
            flock($this->push, LOCK_UN);
            fclose($this->push);
        }
        parent::tearDown();
    }

    public function test_the_work_runs_holding_the_lock_when_no_push_holds_it(): void
    {
        $ran = false;

        $locked = CacheRegistryLock::exclusive(function () use (&$ran): void {
            $ran = true;
        }, 0);

        $this->assertTrue($locked);
        $this->assertTrue($ran);
    }

    public function test_a_push_that_never_lets_go_gives_up_after_the_wait(): void
    {
        $this->holdAsAPush();
        $ran = false;
        $started = microtime(true);

        $locked = CacheRegistryLock::exclusive(function () use (&$ran): void {
            $ran = true;
        }, 1);

        $this->assertFalse($locked);
        $this->assertFalse($ran);
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_the_lock_is_free_again_once_the_work_is_done(): void
    {
        CacheRegistryLock::exclusive(static function (): void {}, 0);

        $this->holdAsAPush();

        $this->assertIsResource($this->push);
    }

    private function holdAsAPush(): void
    {
        $path = DindImageStore::pushLock();
        @touch($path);
        $handle = fopen($path, 'r');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_SH | LOCK_NB));
        $this->push = $handle;
    }
}
