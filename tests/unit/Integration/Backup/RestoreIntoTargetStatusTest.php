<?php

namespace Tests\Integration\Backup;

use App\Lib\Project\ProjectRestore;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A restore-into leaves its project `pending` for `active` when it ends, and only that: a status someone else saved
 * meanwhile, such as a suspension, is not overwritten with `active`.
 */
class RestoreIntoTargetStatusTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_failed_restore_into_makes_its_pending_project_active(): void
    {
        $target = $this->pendingTarget();

        app(ProjectRestore::class)->markFailed($target, 'The backup no longer exists.');

        $this->assertSame('active', $target->refresh()->status);
        $this->assertSame('failed', $target->asyncStatus()['restore'] ?? null);
    }

    public function test_a_failed_restore_into_keeps_a_suspension_saved_while_it_ran(): void
    {
        $target = $this->pendingTarget();
        User::query()->whereKey($target->getKey())->update(['status' => 'suspended']);

        app(ProjectRestore::class)->markFailed($target, 'The backup no longer exists.');

        $this->assertSame('suspended', $target->refresh()->status);
        $this->assertSame('failed', $target->asyncStatus()['restore'] ?? null);
    }

    private function pendingTarget(): User
    {
        $target = $this->makeUser('dst', ['template' => 'default', 'async_status' => ['restore' => 'pending']]);
        $target->status = 'pending';
        $target->save();

        return $target;
    }
}
