<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\Runtime;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The disk quota and the container's memory and CPU limits are the ones the project stores, whichever request or
 * rebuild applies them last.
 */
class ProjectLimitsApplyTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<array{0: string, 1: int|float|null}> what each apply put on the account, read from the model it holds */
    public array $applied = [];

    public ?User $model = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    protected function tearDown(): void
    {
        User::flushEventListeners();
        Cache::lock('project-limits:site')->forceRelease();
        parent::tearDown();
    }

    public function test_the_quota_set_is_the_disk_limit_stored_when_it_is_set(): void
    {
        $this->makeUser('site', ['template' => 'wordpress', 'disk_space_limit' => 300]);
        $this->bindAccount();
        $this->anotherRequestSavesRightAfter('site', ['disk_space_limit' => 900]);

        $this->putJson('/api/projects/site', ['disk_space_limit' => 600])->assertOk();

        $this->assertSame(900, User::findByUsernameOrFail('site')->getDiskSpaceLimit());
        $this->assertSame([['quota', 900]], $this->applied);
    }

    public function test_the_memory_and_cpu_put_on_the_container_are_the_ones_stored_when_they_are_put(): void
    {
        $this->makeUser('site', ['template' => 'wordpress', 'memory_limit' => 512, 'cpu_limit' => 1.0]);
        $this->bindAccount();
        $this->anotherRequestSavesRightAfter('site', ['memory_limit' => 896, 'cpu_limit' => 2.0]);

        $this->putJson('/api/projects/site', ['memory_limit' => 768, 'cpu_limit' => 0.5])->assertOk();

        $this->assertSame(896, User::findByUsernameOrFail('site')->getMemoryLimit());
        $this->assertSame([['memory', 896], ['cpu', 2.0]], $this->applied);
    }

    public function test_a_limit_change_waits_for_the_one_being_applied(): void
    {
        config(['limits.apply_lock_wait_seconds' => 0]);
        $this->makeUser('site', ['template' => 'wordpress', 'memory_limit' => 512]);
        $this->bindAccount();
        $held = Cache::lock('project-limits:site', 60);
        $this->assertTrue($held->get());

        $this->putJson('/api/projects/site', ['memory_limit' => 768])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'limits_busy');

        $this->assertSame([], $this->applied, 'nothing is put on the account while another change holds it');
        $this->assertSame(768, User::findByUsernameOrFail('site')->getMemoryLimit(), 'the limit is saved');
    }

    public function test_a_limit_saved_while_the_project_rebuilds_is_on_the_account_after_it(): void
    {
        $user = $this->makeUser('site', ['template' => 'wordpress', 'memory_limit' => 512, 'cpu_limit' => 0.5, 'disk_space_limit' => 300]);
        $project = $this->account($this->system(), $user, function (): void {
            $other = User::findByUsernameOrFail('site');
            $other->setDetails(['memory_limit' => 1024, 'cpu_limit' => 2.0, 'disk_space_limit' => 800]);
            $other->save();
        });

        $project->rebuildFromSource();

        $this->assertSame([
            ['quota', 300],
            ['render', 512],
            ['quota', 800],
            ['memory', 1024],
            ['cpu', 2.0],
        ], $this->applied);
    }

    public function test_a_rebuild_with_no_limit_saved_meanwhile_puts_nothing_again(): void
    {
        $user = $this->makeUser('site', ['template' => 'wordpress', 'memory_limit' => 512, 'disk_space_limit' => 300]);

        $this->account($this->system(), $user)->rebuildFromSource();

        $this->assertSame([['quota', 300], ['render', 512]], $this->applied);
    }

    /** @param  array<string, mixed>  $limits */
    private function anotherRequestSavesRightAfter(string $username, array $limits): void
    {
        $done = false;
        User::saved(static function (User $saved) use ($username, $limits, &$done): void {
            if ($done || $saved->username !== $username) {
                return;
            }
            $done = true;
            $other = User::findByUsernameOrFail($username);
            $other->setDetails($limits);
            $other->save();
        });
    }

    private function bindAccount(): void
    {
        $test = $this;
        $this->app->instance(System::class, new class($test) extends System
        {
            public function __construct(private readonly ProjectLimitsApplyTest $test) {}

            public function project(User $model): ProjectAggregate
            {
                $this->test->model = $model;

                return $this->test->account($this, $model);
            }

            public function webserver(): Webserver
            {
                return $this->test->webserverServingLiteSpeed($this);
            }
        });
    }

    private function system(): System
    {
        $test = $this;

        return new class($test) extends System
        {
            public function __construct(private readonly ProjectLimitsApplyTest $test) {}

            public function webserver(): Webserver
            {
                return $this->test->webserverServingLiteSpeed($this);
            }
        };
    }

    public function webserverServingLiteSpeed(System $system): Webserver
    {
        return new class($system) extends Webserver
        {
            public function phpServingWebserver(): string
            {
                return 'litespeed';
            }
        };
    }

    /** A running PHP hosting account whose host side only records what is applied to it. */
    public function account(System $system, User $model, ?\Closure $duringRender = null): ProjectAggregate
    {
        $this->model = $model;
        $runtime = $this->runtime();

        return new class($system, $model, $runtime, $this, $duringRender) extends ProjectAggregate
        {
            public function __construct(
                System $system,
                User $model,
                private readonly Runtime $fake,
                private readonly ProjectLimitsApplyTest $test,
                private readonly ?\Closure $duringRender,
            ) {
                parent::__construct($system, $model);
            }

            public function runtime(): Runtime
            {
                return $this->fake;
            }

            public function configureQuota(): bool
            {
                $this->test->applied[] = ['quota', $this->model()->getDiskSpaceLimit()];

                return true;
            }

            public function prepareLinuxIsolation(): void
            {
                $this->configureQuota();
            }

            public function isRunning(): bool
            {
                return true;
            }

            public function createFromTemplate(): void
            {
                $this->test->applied[] = ['render', $this->model()->getMemoryLimit()];
                if ($this->duringRender !== null) {
                    ($this->duringRender)();
                }
            }

            public function up(): void {}
        };
    }

    private function runtime(): PhpHosting
    {
        /** @var PhpHosting&MockInterface $runtime */
        $runtime = Mockery::mock(PhpHosting::class);
        $runtime->shouldReceive('applyMemoryLimit')->andReturnUsing(function (): void {
            $this->applied[] = ['memory', $this->model?->getMemoryLimit()];
        });
        $runtime->shouldReceive('applyCpuLimit')->andReturnUsing(function (): void {
            $this->applied[] = ['cpu', $this->model?->getCpuLimit()];
        });

        return $runtime;
    }
}
