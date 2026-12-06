<?php

namespace Tests\Integration\Console\Users;

use App\Console\Commands\Users\Rebuild;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Source\ArchiveImportMode;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Webserver;
use App\Support\ProcessPool;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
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

    public bool $wipeFails = false;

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

                    public function rebuildDomains(): void
                    {
                        $this->test->calls[] = 'host vhosts';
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
                throw new RuntimeException("{$call} failed");
            }
        }
    }

    /** @var list<array{list<string>, int}> argv of each process a switch started, and its concurrency */
    public array $started = [];

    /** @var list<string> the steps taken while the webserver config lock was held */
    public array $lockedDuring = [];

    /** The usernames whose process exits non-zero. */
    public array $memberFails = [];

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
            'alice rebuild', 'alice domains', 'alice wait', 'alice reload',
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
        $dirs = array_values(array_filter($this->calls, static fn ($call): bool => is_string($call) && str_starts_with($call, 'rm -rf')));
        $this->assertCount(1, $dirs, 'the vhosts directory is wiped once, by the switch');
        $this->assertSame(1, count(array_keys($this->calls, 'host vhosts', true)), 'and the host rendered once');
        $this->assertSame('host vhosts', $this->calls[array_key_last($this->calls)]);
        $this->assertNotContains('apanel rebuild', $this->calls);
        $this->assertStringContainsString('Rebuilding 3 PHP hosting projects, 2 at a time...', $this->printed);
        $this->assertStringContainsString("Rebuilding project 'carol'...", $this->printed);
        $this->assertLessThan(
            strpos($this->printed, "Leaving project 'apanel'"),
            strpos($this->printed, "Rebuilding project 'carol'"),
            'every PHP project before any container project',
        );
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

    public function test_one_project_of_a_switch_leaves_the_host_wide_steps_to_the_switch(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'alice', '--webserver-switch' => true, '--switch-member' => true, '--wipe-vhosts-dir' => true]));

        $this->assertSame(['alice wipe configs', 'alice rebuild', 'alice domains', 'alice wait', 'alice reload'], $this->calls);
    }

    public function test_one_project_of_a_switch_writes_and_reloads_the_webserver_config_only_while_it_holds_the_lock(): void
    {
        $this->assertSame(0, $this->rebuild(['--project' => 'alice', '--webserver-switch' => true, '--switch-member' => true, '--wipe-vhosts-dir' => true]));

        $this->assertSame(['alice wipe configs', 'alice domains', 'alice reload'], $this->lockedDuring);
        $lock = Cache::lock(Rebuild::WEBSERVER_CONFIG_LOCK, 1);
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
        $this->assertSame(['bob wipe configs', 'bob rebuild', "rm -rf {$dir}/* {$dir}/.[!.]* {$dir}/..?*", 'host vhosts'], $this->calls);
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
}
