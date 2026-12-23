<?php

namespace Tests\Integration\Console\Users;

use App\Console\Commands\Users\Rebuild;
use App\Exceptions\DeployAlreadyRunningException;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Source\ArchiveImportMode;
use App\Lib\Domains\DomainPhpVersion;
use App\Models\Domain as DomainModel;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Webserver;
use App\Support\ProcessPool;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingSystem;
use Tests\TestCase;

/** `project:rebuild`: what it rebuilds for each project, in order, and the host-wide vhost rebuild it ends with. */
class RebuildCommandTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string|array<int, string>> */
    public array $calls = [];

    /** @var list<string> */
    public array $failing = [];

    /** @var list<string> the steps that fail as a second deploy, the account's deploy lock being held */
    public array $deploying = [];

    /** @var array<string, int> how many more times the test says a project's deploy lock is held */
    public array $lockHeld = [];

    public bool $wipeFails = false;

    /**
     * What serves the PHP sites the switch goes to. nginx-proxy is what the engine directory of these tests gives (no
     * shared PHP server); answered here, a memo another test left in Webserver does not reach this class.
     */
    public string $phpServing = 'nginx-proxy';

    private string $printed = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->makeMainDomain($this->makeUser('alice'), 'alice.example.test');
        $this->makeUser('bob');
        $test = $this;
        $this->app->instance(System::class, new class($test) extends RecordingSystem
        {
            public function __construct(private readonly RebuildCommandTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->calls[] = $cmd;
                if ($this->test->wipeFails) {
                    throw new \Exception('rm failed');
                }

                return '';
            }

            public function webserver(): Webserver
            {
                $test = $this->test;

                return new class($this, $test) extends Webserver
                {
                    public function __construct(System $system, private readonly RebuildCommandTest $test)
                    {
                        parent::__construct($system);
                    }

                    public function getCurrentWebserver(): string
                    {
                        return 'nginx-proxy';
                    }

                    public function phpServingWebserver(): string
                    {
                        return $this->test->phpServing;
                    }

                    public function rebuildDomains(): void
                    {
                        $this->test->calls[] = 'host vhosts';
                    }

                    public function routeOnFront(DomainModel ...$domains): void
                    {
                        $lock = Cache::lock(Rebuild::WEBSERVER_CONFIG_LOCK, 1);
                        $held = $lock->get();
                        if ($held) {
                            $lock->release();
                        }
                        foreach ($domains as $domain) {
                            $this->test->calls[] = 'route '.$domain->domain;
                            if (! $held) {
                                $this->test->lockedDuring[] = 'route '.$domain->domain;
                            }
                        }
                    }
                };
            }
        });
    }

    public function record(string $call): void
    {
        $this->calls[] = $call;
        foreach ($this->failing as $failing) {
            if ($call === $failing) {
                if (in_array($call, $this->deploying, true)) {
                    throw new DeployAlreadyRunningException('A deployment is already running for this user.');
                }
                throw new RuntimeException("{$call} failed");
            }
        }
    }

    /** @var list<array{list<string>, int}> argv of each process a switch started, and its concurrency */
    public array $started = [];

    /** @var list<string> the steps taken while the webserver config lock was held */
    public array $lockedDuring = [];

    /** @var list<string> the steps taken while the project's PHP version lock was free */
    public array $phpVersionLockFreeDuring = [];

    /** The usernames whose process exits non-zero. */
    public array $memberFails = [];

    /** @var list<string> the projects deleted just before their process starts */
    public array $deletedBeforeStart = [];

    private function rebuild(array $input): int
    {
        [$code, $this->printed] = $this->runCommand($input);

        return $code;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{int, string}
     */
    public function runCommand(array $input): array
    {
        $test = $this;
        $command = new class($test) extends Rebuild
        {
            public function __construct(private readonly RebuildCommandTest $test)
            {
                parent::__construct();
            }

            /** Each process the switch would start runs here, in turn, as the command it would run. */
            protected function pool(): ProcessPool
            {
                $test = $this->test;

                return new class($test) extends ProcessPool
                {
                    public function __construct(private readonly RebuildCommandTest $test) {}

                    public function run(array $commands, int $concurrency, callable $finished): void
                    {
                        foreach ($commands as $key => $argv) {
                            if (in_array($key, $this->test->deletedBeforeStart, true)) {
                                User::query()->where('username', $key)->delete();
                            }
                            $this->test->started[] = [$argv, $concurrency];
                            $input = [];
                            foreach (array_slice($argv, 3) as $arg) {
                                [$name, $value] = array_pad(explode('=', $arg, 2), 2, true);
                                $input[$name] = $value;
                            }
                            [$code, $output] = $this->test->runCommand($input);
                            if (in_array($key, $this->test->memberFails, true)) {
                                $code = 1;
                            }
                            $finished($key, $code, $output, 0.1);
                        }
                    }
                };
            }

            /**
             * The test's own answer to "is this project deploying": the lock is held for a while, then it is not.
             * Whatever the test does not name is the real lock.
             */
            protected function projectIsDeploying(string $username): bool
            {
                if (($this->test->lockHeld[$username] ?? 0) > 0) {
                    $this->test->lockHeld[$username]--;

                    return true;
                }

                return parent::projectIsDeploying($username);
            }

            /** No two seconds between looks: the wait runs as fast as the test lets a project go. */
            protected function deployWaitPollSeconds(): int
            {
                return 0;
            }

            protected function project(User $user): Project
            {
                $test = $this->test;

                return new class(new RecordingSystem(), $user, $test) extends Project
                {
                    public function __construct(System $system, User $user, private readonly RebuildCommandTest $test)
                    {
                        parent::__construct($system, $user);
                    }

                    private function step(string $step): void
                    {
                        $lock = Cache::lock(Rebuild::WEBSERVER_CONFIG_LOCK, 1);
                        if ($lock->get()) {
                            $lock->release();
                        } else {
                            $this->test->lockedDuring[] = $this->model()->username.' '.$step;
                        }
                        $phpLock = Cache::lock(DomainPhpVersion::lockKey($this->model()), 1);
                        if ($phpLock->get()) {
                            $phpLock->release();
                            $this->test->phpVersionLockFreeDuring[] = $this->model()->username.' '.$step;
                        }
                        $this->test->record($this->model()->username.' '.$step);
                    }

                    public function deleteAllDomainsConfigs(): void
                    {
                        $this->step('wipe configs');
                    }

                    public function rebuildFromSource(?DeployLogger $deployLogger = null, ?string $zipPath = null, ArchiveImportMode $mode = ArchiveImportMode::Replace): void
                    {
                        $this->step('rebuild');
                    }

                    public function rebuildDomains(): void
                    {
                        $this->step('domains');
                    }

                    public function waitForAllRunning(int $tries = 12, int $intervalSeconds = 5): void
                    {
                        $this->step('wait');
                    }

                    public function reloadWebserver(): void
                    {
                        $this->step('reload');
                    }
                };
            }
        };
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($input), $output);

        return [$code, $output->fetch()];
    }

    public function test_every_project_is_rebuilt_and_only_one_with_domains_has_them_redone(): void
    {
        $this->assertSame(0, $this->rebuild(['--all' => true]));

        $this->assertSame([
            'alice rebuild', 'alice domains', 'alice wait', 'alice reload',
            'bob rebuild',
            'host vhosts',
        ], $this->calls);
        $this->assertStringContainsString("Rebuilding project 'alice'...", $this->printed);
        $this->assertMatchesRegularExpression('/  Finished rebuilding project in \d+\.\d s\./', $this->printed);
    }

    /**
     * webserver.sh's rebuild: the PHP hosting projects first, as their sites are down until each is on the new stack,
     * and a container project (the panel, a Docker or git project) left running, never redeployed.
     */
    public function test_a_webserver_switch_rebuilds_the_php_projects_first_and_leaves_container_projects_running(): void
    {
        $panel = $this->makeUser('apanel', ['template' => 'dind']);
        $this->makeMainDomain($panel, 'panel.example.test');
        $this->makeUser('carol');

        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true, '--concurrency' => '1']));

        $this->assertSame([
            'alice rebuild', 'alice domains', 'alice wait', 'alice reload', 'route alice.example.test',
            'bob rebuild',
            'carol rebuild',
            'host vhosts',
        ], $this->calls);
        $this->assertSame([], $this->started, 'one at a time: no process of its own');
        $this->assertNotContains('apanel rebuild', $this->calls);
        $this->assertStringContainsString("Leaving project 'apanel' running", $this->printed);
        $this->assertLessThan(
            strpos($this->printed, "Leaving project 'apanel'"),
            strpos($this->printed, "Rebuilding project 'carol'"),
            'every PHP project before any container project',
        );
    }

    /**
     * A site is down only while its own project is rebuilt: the front routes it through the new PHP webserver as soon
     * as that project is done, not when the whole fleet is, which on a hundred projects is minutes of 502.
     */
    public function test_a_webserver_switch_routes_each_project_as_soon_as_it_is_rebuilt(): void
    {
        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true, '--concurrency' => '1']));

        $calls = array_values(array_filter($this->calls, static fn ($call): bool => is_string($call)));
        $this->assertSame('route alice.example.test', $calls[4], 'right after its own project is rebuilt and reloaded');
        $this->assertSame('bob rebuild', $calls[5], 'before the next project is started');
        $this->assertSame('host vhosts', $calls[array_key_last($calls)], 'the host-wide render still ends the switch');
    }

    /**
     * Every PHP site is down until its own project is on the new stack, so a switch rebuilds them side by side, each
     * in a process of its own; the host's vhosts are wiped and rendered once, by the switch, after all of them.
     */
    public function test_a_webserver_switch_rebuilds_its_php_projects_side_by_side_then_renders_the_host_once(): void
    {
        $panel = $this->makeUser('apanel', ['template' => 'dind']);
        $this->makeMainDomain($panel, 'panel.example.test');
        $this->makeUser('carol');
        config(['deploy.webserver_switch_concurrency' => 2]);

        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true, '--wipe-vhosts-dir' => true]));

        $member = static fn (string $name): array => [[PHP_BINARY, base_path('artisan'), 'project:rebuild', "--project={$name}",
            '--webserver-switch', '--switch-member', '--wipe-vhosts-dir'], 2];
        $this->assertSame([$member('alice'), $member('bob'), $member('carol')], $this->started);
        $dirs = array_values(array_filter($this->calls, static fn ($call): bool => str_contains(self::commandLine($call), '/vhosts')));
        $this->assertCount(1, $dirs, 'the vhosts directory is wiped once, by the switch');
        $this->assertSame(1, count(array_keys($this->calls, 'host vhosts', true)), 'and the host rendered once');
        $this->assertSame('host vhosts', $this->calls[array_key_last($this->calls)]);
        $this->assertNotContains('apanel rebuild', $this->calls);
        $this->assertStringContainsString('Rebuilding 3 PHP hosting projects, 2 at a time...', $this->printed);
        $this->assertStringContainsString("Rebuilding project 'carol'...", $this->printed);
        $this->assertStringNotContainsString('Waiting for project', $this->printed, 'nothing is deploying: the switch waits for nobody');
        $this->assertLessThan(
            strpos($this->printed, "Leaving project 'apanel'"),
            strpos($this->printed, "Rebuilding project 'carol'"),
            'every PHP project before any container project',
        );
    }

    /**
     * (Open)LiteSpeed keeps the account addresses it resolved at its start. Projects rebuilt side by side
     * recreated their containers together, took each other's addresses, and until the restart at the end of the switch
     * one account's PHP ran another's docroot. A switch to either rebuilds one project at a time, whatever
     * deploy.webserver_switch_concurrency says; an explicit --concurrency still wins, and other webservers keep the setting.
     */
    public function test_a_switch_to_litespeed_or_openlitespeed_rebuilds_one_project_at_a_time(): void
    {
        config(['deploy.webserver_switch_concurrency' => 4]);
        $inTurn = [
            'alice rebuild', 'alice domains', 'alice wait', 'alice reload', 'route alice.example.test',
            'bob rebuild',
            'host vhosts',
        ];

        foreach (['openlitespeed', 'litespeed'] as $server) {
            $this->phpServing = $server;
            $this->calls = [];
            $this->started = [];

            $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true]));

            $this->assertSame([], $this->started, "{$server}: no project rebuilt in a process of its own, beside another");
            $this->assertSame($inTurn, array_values(array_filter($this->calls, 'is_string')), "{$server}: one project after the other");
        }

        $this->started = [];
        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true, '--concurrency' => '2']));
        $this->assertSame([2, 2], array_column($this->started, 1), 'an explicit --concurrency still wins');

        $this->phpServing = 'apache';
        $this->started = [];
        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true]));
        $this->assertSame([2, 2], array_column($this->started, 1), 'apache: side by side, as before');
    }

    public function test_a_failed_project_process_fails_the_switch_and_the_rest_still_finish(): void
    {
        $this->makeUser('carol');
        $this->memberFails = ['bob'];

        $this->assertSame(1, $this->rebuild(['--all' => true, '--webserver-switch' => true]));

        $this->assertCount(3, $this->started);
        $this->assertStringContainsString("Rebuilding project 'bob' failed (exit 1).", $this->printed);
        $this->assertSame('host vhosts', $this->calls[array_key_last($this->calls)]);
    }

    /**
     * A project deleted while the switch ran failed its process on "Invalid username", the switch failed and
     * webserver.sh rolled every project back to the old webserver. The deleted project is skipped; the rest finish.
     */
    public function test_a_project_deleted_while_the_switch_runs_is_skipped_and_the_switch_succeeds(): void
    {
        $this->makeUser('carol');
        $this->deletedBeforeStart = ['bob'];

        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true]));

        $this->assertCount(3, $this->started);
        $this->assertStringContainsString("Skipping 'bob': the project no longer exists.", $this->printed);
        $this->assertStringNotContainsString("Rebuilding project 'bob' failed", $this->printed);
        $this->assertSame('host vhosts', $this->calls[array_key_last($this->calls)]);
    }

    /** A project that still exists and whose process failed still fails the switch. */
    public function test_a_failed_process_of_a_project_that_still_exists_still_fails_the_switch(): void
    {
        $this->makeUser('carol');
        $this->memberFails = ['carol'];
        $this->deletedBeforeStart = ['bob'];

        $this->assertSame(1, $this->rebuild(['--all' => true, '--webserver-switch' => true]));

        $this->assertStringContainsString("Rebuilding project 'carol' failed (exit 1).", $this->printed);
    }

    /** A switch that failed on one project says which one failed, and why, in one line. */
    public function test_a_failed_project_process_is_reported_with_its_reason(): void
    {
        $this->makeUser('carol');
        $this->failing = ['bob rebuild'];

        $this->assertSame(1, $this->rebuild(['--all' => true, '--webserver-switch' => true]));

        $this->assertCount(3, $this->started);
        $this->assertStringContainsString("  Project 'bob' failed: bob rebuild failed", $this->printed);
    }

    /** A project rebuilt while it is deploying fails on the account's deploy lock: the line says which and why. */
    public function test_a_project_that_is_deploying_is_named_with_the_reason_when_its_rebuild_fails(): void
    {
        $this->failing = ['alice rebuild'];
        $this->deploying = ['alice rebuild'];

        $this->assertSame(1, $this->rebuild(['--all' => true, '--webserver-switch' => true, '--concurrency' => '1']));

        $this->assertStringContainsString("Project 'alice' is deploying (A deployment is already running for this user).", $this->printed);
        $this->assertStringContainsString("Rebuilding project 'alice'...", $this->printed);
    }

    /** A project that is deploying is waited for before anything is rebuilt: its sites are never taken down for it. */
    public function test_a_webserver_switch_waits_for_a_project_that_is_deploying_before_rebuilding_it(): void
    {
        $this->lockHeld = ['alice' => 1];

        [$code, $printed] = $this->runCommand(['--all' => true, '--webserver-switch' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString("Waiting for project 'alice' to finish deploying before rebuilding it for the PHP webserver switch", $printed);
        $this->assertCount(2, $this->started, 'both projects are rebuilt once the deploy is over');
        $this->assertStringContainsString("Rebuilding project 'alice'...", $printed);
    }

    /** The wait is bounded: a project still deploying when it runs out refuses the switch before it touches anything. */
    public function test_a_project_still_deploying_when_the_wait_runs_out_refuses_the_switch_before_any_rebuild(): void
    {
        $lock = DeployLock::acquireFor('alice', 'deploy');

        try {
            putenv(Rebuild::DEPLOY_WAIT_SECONDS_ENV.'=0');
            [$code, $printed] = $this->runCommand(['--all' => true, '--webserver-switch' => true, '--wipe-vhosts-dir' => true]);
        } finally {
            putenv(Rebuild::DEPLOY_WAIT_SECONDS_ENV);
            $lock->release();
            DeployLogger::deleteUserLogs('alice');
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Waiting for project 'alice' to finish deploying before rebuilding it for the PHP webserver switch", $printed);
        $this->assertStringContainsString(
            "Project 'alice' is still deploying after waiting 0 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch.",
            $printed,
        );
        $this->assertSame([], $this->calls, 'no project is touched, and the host vhosts are not rendered');
        $this->assertSame([], $this->started, 'and no process is started for one');
    }

    /**
     * webserver.sh waits for deploying projects before it stops the PHP webserver it replaces, so the sites keep
     * being served while it waits. The wait alone rebuilds nothing.
     */
    public function test_wait_for_deploys_waits_for_a_deploying_project_and_rebuilds_nothing(): void
    {
        $this->lockHeld = ['alice' => 2];

        [$code, $printed] = $this->runCommand(['--all' => true, '--wait-for-deploys' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString("Waiting for project 'alice' to finish deploying before rebuilding it for the PHP webserver switch", $printed);
        $this->assertSame(0, $this->lockHeld['alice'], 'it looked again until the deploy was over');
        $this->assertSame([], $this->calls, 'no project is touched');
        $this->assertSame([], $this->started, 'and no process is started for one');
        $this->assertStringNotContainsString('Rebuilding', $printed);
    }

    public function test_wait_for_deploys_refuses_with_the_project_still_deploying_when_the_wait_runs_out(): void
    {
        $lock = DeployLock::acquireFor('alice', 'deploy');

        try {
            putenv(Rebuild::DEPLOY_WAIT_SECONDS_ENV.'=0');
            [$code, $printed] = $this->runCommand(['--all' => true, '--wait-for-deploys' => true]);
        } finally {
            putenv(Rebuild::DEPLOY_WAIT_SECONDS_ENV);
            $lock->release();
            DeployLogger::deleteUserLogs('alice');
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString(
            "Project 'alice' is still deploying after waiting 0 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch.",
            $printed,
        );
        $this->assertSame([], $this->calls);
        $this->assertSame([], $this->started);
    }

    /**
     * A deploy started after the switch's own wait holds the project's lock; the switch waits for it rather than fail
     * the rebuild and roll back with every PHP site on a stopped webserver.
     */
    public function test_one_project_of_a_switch_waits_for_a_deploy_started_after_the_switch_waited(): void
    {
        $this->lockHeld = ['alice' => 1];

        [$code, $printed] = $this->runCommand(['--project' => 'alice', '--webserver-switch' => true, '--switch-member' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString("Waiting for project 'alice' to finish deploying before rebuilding it for the PHP webserver switch", $printed);
        $this->assertSame(0, $this->lockHeld['alice'], 'it looked again until the deploy was over');
        $this->assertContains('alice rebuild', $this->calls);
    }

    public function test_one_project_of_a_switch_leaves_the_host_wide_steps_to_the_switch(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'alice', '--webserver-switch' => true, '--switch-member' => true, '--wipe-vhosts-dir' => true]));

        $this->assertSame(
            ['alice wipe configs', 'alice rebuild', 'alice domains', 'alice wait', 'alice reload', 'route alice.example.test'],
            $this->calls,
        );
    }

    public function test_one_project_of_a_switch_writes_and_reloads_the_webserver_config_only_while_it_holds_the_lock(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'alice', '--webserver-switch' => true, '--switch-member' => true, '--wipe-vhosts-dir' => true]));

        $this->assertSame(['alice wipe configs', 'alice domains', 'alice reload', 'route alice.example.test'], $this->lockedDuring);
        $lock = Cache::lock(Rebuild::WEBSERVER_CONFIG_LOCK, 1);
        $this->assertTrue($lock->get(), 'and it is let go');
        $lock->release();
    }

    /**
     * A PHP version change writes the same services and pool as the switch's rebuild, so the project is rebuilt only
     * while it holds the lock a version change takes, and lets it go.
     */
    public function test_one_project_of_a_switch_is_rebuilt_only_while_it_holds_its_php_version_lock(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'alice', '--webserver-switch' => true, '--switch-member' => true]));

        $this->assertSame(['alice rebuild', 'alice domains', 'alice wait', 'alice reload', 'route alice.example.test'], $this->calls);
        $this->assertSame([], $this->phpVersionLockFreeDuring);
        $alice = User::query()->where('username', 'alice')->firstOrFail();
        $lock = Cache::lock(DomainPhpVersion::lockKey($alice), 1);
        $this->assertTrue($lock->get(), 'and it is let go');
        $lock->release();
    }

    public function test_a_rebuild_outside_a_switch_takes_no_lock(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'alice', '--wipe-vhosts-dir' => true]));

        $this->assertSame([], $this->lockedDuring);
    }

    public function test_wiping_the_vhosts_clears_each_projects_configs_and_the_webservers_directory(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'bob', '--wipe-vhosts-dir' => true]));

        $dir = app(System::class)->engineDirPath().'/webserver-config/nginx-proxy/vhosts';
        $this->assertCount(4, $this->calls);
        $this->assertSame(['bob wipe configs', 'bob rebuild'], array_slice($this->calls, 0, 2));
        $this->assertStringContainsString($dir, self::commandLine($this->calls[2]));
        $this->assertSame('host vhosts', $this->calls[3]);
    }

    /**
     * The wipe that ends a switch ran before the render that ends it, and every site was without its vhost until the
     * render wrote it again: a webserver reloaded in between (OpenLiteSpeed drops a vhost whose file is gone) answered
     * 404 for those sites. A stored domain's vhost stays for the render to write in place; everything else goes.
     */
    public function test_the_wipe_keeps_each_stored_domains_vhost_for_the_render_to_write_again(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'bob', '--wipe-vhosts-dir' => true]));

        $dir = app(System::class)->engineDirPath().'/webserver-config/nginx-proxy/vhosts';
        $wipe = array_values(array_filter($this->calls, static fn ($call): bool => str_contains(self::commandLine($call), $dir)));
        $this->assertCount(1, $wipe);

        $vhosts = sys_get_temp_dir().'/pa-rebuild-vhosts-'.bin2hex(random_bytes(4));
        mkdir($vhosts.'/leftover-dir', 0777, true);
        foreach (['alice.example.test.conf', 'gone.example.test.conf', 'app-lite.conf', '.hidden', 'leftover-dir/file'] as $file) {
            file_put_contents("{$vhosts}/{$file}", 'x');
        }

        $command = str_replace($dir, $vhosts, $wipe[0]);
        $this->assertStringNotContainsString($dir, self::commandLine($command));

        try {
            $process = is_array($command) ? new Process(array_values($command)) : Process::fromShellCommandline($command);
            $process->run();
            $left = array_values(array_diff(scandir($vhosts) ?: [], ['.', '..']));
        } finally {
            exec('rm -rf '.escapeshellarg($vhosts));
        }

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(['alice.example.test.conf'], $left);
    }

    public function test_a_failed_wipe_of_the_directory_still_rebuilds_the_host_vhosts(): void
    {
        $this->wipeFails = true;

        $this->assertSame(0, $this->rebuild(['--project' => 'bob', '--wipe-vhosts-dir' => true]));

        $this->assertSame('host vhosts', $this->calls[array_key_last($this->calls)]);
    }

    public function test_one_failed_project_fails_the_run_and_the_next_is_still_rebuilt(): void
    {
        $this->failing = ['alice rebuild'];

        $this->assertSame(1, $this->rebuild(['--all' => true]));

        $this->assertSame(['alice rebuild', 'bob rebuild', 'host vhosts'], $this->calls);
        $this->assertStringContainsString('alice rebuild failed', $this->printed);
    }

    public function test_allowed_failures_are_tried_again_and_named_without_failing_the_run(): void
    {
        $this->makeUser('carol');
        $this->failing = ['alice rebuild'];

        $this->assertSame(0, $this->rebuild(['--all' => true, '--allow-failures' => true]));

        $this->assertSame(['alice rebuild', 'bob rebuild', 'carol rebuild', 'alice rebuild', 'host vhosts'], $this->calls);
        $this->assertStringContainsString("Not rebuilt: alice\n", $this->printed);
    }

    public function test_allowed_failures_of_a_switch_run_side_by_side_do_not_fail_it_either(): void
    {
        $this->makeUser('carol');
        $this->memberFails = ['bob'];

        $this->assertSame(0, $this->rebuild(['--all' => true, '--webserver-switch' => true, '--allow-failures' => true]));

        $this->assertContains('bob rebuild', $this->calls, 'tried again once the others are done');
        $this->assertStringNotContainsString('Not rebuilt', $this->printed);
    }

    public function test_the_run_still_fails_when_most_projects_fail(): void
    {
        $this->makeUser('carol');
        $this->failing = ['alice rebuild', 'bob rebuild'];

        $this->assertSame(1, $this->rebuild(['--all' => true, '--allow-failures' => true]));

        $this->assertSame(['alice rebuild', 'bob rebuild', 'carol rebuild', 'host vhosts'], $this->calls);
    }

    /** @param  string|array<int, string>  $call */
    private static function commandLine(string|array $call): string
    {
        return is_array($call) ? implode(' ', $call) : $call;
    }
}
