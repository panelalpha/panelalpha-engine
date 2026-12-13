<?php

namespace Tests\Integration\Domains;

use App\Exceptions\ProjectBusyException;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Lib\Domains\MainDomainRename;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Domain as ProjectDomain;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Two renames of one project's main domain at once: the second, which read the project after the first
 * claimed its new name but before the domain rows were swapped, renamed the same old row again, and the project was
 * left with two `main` rows, both served and neither deletable.
 */
class MainDomainRenameRaceTest extends TestCase
{
    use InMemoryDatabase;

    /** @var array<string, ProjectDomain&MockInterface> */
    private array $vhosts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['license_key' => 'K', 'default_ipv4' => TestNetwork::public(10)]);
        config(['connect.url' => 'https://connect.panelalpha.com']);
        $this->app->instance(System::class, $this->hostWithVhosts());
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_rename_sent_while_another_runs_is_refused_and_one_main_row_is_left(): void
    {
        $user = $this->makeUser('shop', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($user, 'old.example.test');
        $this->vhost('old.example.test')->allows('delete');
        $this->vhost('second.example.test')->allows('create');
        $second = null;
        $this->vhost('first.example.test')->allows('create')->andReturnUsing(function () use ($user, &$second): void {
            // The second request reads the project now: its name is already claimed, its rows not yet swapped.
            try {
                MainDomainRename::apply(User::query()->findOrFail($user->id), 'second.example.test');
                $second = 'the second rename went through';
            } catch (ProjectBusyException $e) {
                $second = $e;
            }
        });

        MainDomainRename::apply($user, 'first.example.test');

        $this->assertInstanceOf(ProjectBusyException::class, $second, is_string($second) ? $second : '');
        $this->assertSame(409, $second->getCode());
        $this->assertSame(['first.example.test'], Domain::query()->where('type', 'main')->pluck('domain')->all());
        $this->assertSame('first.example.test', User::query()->whereKey($user->id)->value('domain'));
    }

    public function test_a_rename_puts_right_the_main_rows_an_earlier_race_left(): void
    {
        $user = $this->makeUser('shop', ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($user, 'old.example.test');
        $this->makeMainDomain($user, 'stale.example.test');
        $this->vhost('old.example.test')->allows('delete');
        $this->vhost('new.example.test')->allows('create');

        MainDomainRename::apply($user, 'new.example.test');

        $this->assertSame(['new.example.test'], Domain::query()->where('type', 'main')->pluck('domain')->all());
        $this->assertSame('addon', Domain::query()->where('domain', 'stale.example.test')->value('type'), 'the stale main row stays undeletable');
    }

    /** A rename beside a delete saved its new row after the delete had removed the project's. */
    public function test_a_rename_is_refused_while_the_project_is_being_deleted(): void
    {
        $name = 'ren' . bin2hex(random_bytes(4));
        $this->beforeApplicationDestroyed(static fn () => DeployLogger::deleteUserLogs($name));
        $user = $this->makeUser($name, ['template' => 'wordpress'], 'old.example.test');
        $this->makeMainDomain($user, 'old.example.test');
        $delete = DeployLock::acquireFor($name, DeployLock::HOLDER_DELETE);

        try {
            MainDomainRename::apply($user, 'new.example.test');
            $this->fail('The rename was not refused.');
        } catch (ProjectBusyException $e) {
            $this->assertStringContainsString('is being deleted', $e->getMessage());
        } finally {
            $delete->release();
        }

        $this->assertSame(['old.example.test'], Domain::query()->pluck('domain')->all());
        $this->assertTrue(Cache::lock(MainDomainRename::lockKey($user), 1)->get(), 'a refused rename keeps no lock');
    }

    public function test_a_rename_of_a_project_deleted_meanwhile_adds_no_domain(): void
    {
        $user = $this->makeUser('shop', ['template' => 'wordpress'], 'old.example.test');
        User::query()->whereKey($user->id)->delete();

        try {
            MainDomainRename::apply($user, 'new.example.test');
            $this->fail('The rename was not refused.');
        } catch (ProjectBusyException $e) {
            $this->assertStringContainsString('is being deleted', $e->getMessage());
        }

        $this->assertSame(0, Domain::query()->count());
    }

    private function vhost(string $name): ProjectDomain&MockInterface
    {
        return $this->vhosts[$name] ??= Mockery::mock(ProjectDomain::class);
    }

    /** The recording vhost of $domain, which answers model() with that row. */
    public function vhostOf(Domain $domain): ProjectDomain
    {
        $vhost = $this->vhost((string) $domain->domain);
        $vhost->allows('model')->andReturn($domain);
        $vhost->allows('republishOnHost');

        return $vhost;
    }

    private function hostWithVhosts(): System
    {
        $test = $this;

        return new class ($test) extends System {
            public function __construct(private readonly MainDomainRenameRaceTest $test) {}

            public function project(User $model): Project
            {
                $project = Mockery::mock(Project::class);
                $project->allows('domain')->andReturnUsing(fn (Domain $domain): ProjectDomain => $this->test->vhostOf($domain));

                return $project;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::ok();
            }

            public function runProcessWithCallbacks(
                string|array $cmd,
                array $env = [],
                int $timeout = 600,
                ?callable $onStart = null,
                ?callable $onOutput = null,
                ?StepWatchdog $watchdog = null
            ): Process {
                return FakeProcess::ok();
            }
        };
    }
}
