<?php

namespace Tests\Integration\Console;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Console\Commands\Projects\InstallOnceCommand;
use App\Console\Commands\Users\MoveToTenantNetwork;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The project selection and per-project loop the fleet commands share. */
class ProjectFleetCommandTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        SpyFleetCommand::$touched = [];
        SpyFleetCommand::$afterAllRuns = 0;
        SpyFleetCommand::$failOn = [];
        SpyFleetCommand::$beforeAllThrows = false;
        SpyFleetCommand::$beforeAllSawTouched = null;
        SpyFleetCommand::$deletes = [];
        SpyFleetCommand::$recreateDeleted = false;
        SpyFleetCommand::$excludesDeploys = false;
        SpyFleetCommand::$heldLock = [];

        $this->app[\Illuminate\Contracts\Console\Kernel::class]
            ->registerCommand(new SpyFleetCommand());
    }

    public function test_naming_neither_a_project_nor_all_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('spy:fleet'));
        $this->assertStringContainsString(
            'One of following options is required: `--project=NAME` or `--all`',
            Artisan::output()
        );
        $this->assertSame([], SpyFleetCommand::$touched);
    }

    public function test_an_unknown_project_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('spy:fleet', ['--project' => 'nobody']));
        $this->assertStringContainsString('Invalid username', Artisan::output());
        $this->assertSame([], SpyFleetCommand::$touched);
    }

    public function test_a_named_project_is_the_only_one_touched(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');

        $this->assertSame(0, Artisan::call('spy:fleet', ['--project' => 'alice']));
        $this->assertSame(['alice'], SpyFleetCommand::$touched);
    }

    public function test_all_touches_every_project(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');

        $this->assertSame(0, Artisan::call('spy:fleet', ['--all' => true]));
        $this->assertSame(['alice', 'bob'], SpyFleetCommand::$touched);
    }

    public function test_the_retired_username_option_is_refused(): void
    {
        $this->makeUser('alice');

        $this->expectException(InvalidOptionException::class);

        try {
            Artisan::call('spy:fleet', ['--username' => 'alice']);
        } finally {
            $this->assertSame([], SpyFleetCommand::$touched);
        }
    }

    public function test_the_progress_and_finished_lines_are_printed(): void
    {
        $this->makeUser('alice');

        Artisan::call('spy:fleet', ['--project' => 'alice']);
        $output = Artisan::output();

        $this->assertStringContainsString("Touching 'alice'...", $output);
        $this->assertStringContainsString('  Finished.', $output);
    }

    /** A fleet-wide fix must not stop at the first broken account. */
    public function test_a_project_that_throws_is_reported_and_the_run_continues(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');
        $this->makeUser('carol');
        SpyFleetCommand::$failOn = ['bob'];

        $exit = Artisan::call('spy:fleet', ['--all' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exit, 'a failed project fails the run');
        $this->assertSame(['alice', 'carol'], SpyFleetCommand::$touched);
        $this->assertStringContainsString('bob exploded', $output);
    }

    /** The line that reports a failed project names it and carries the reason, in one line. */
    public function test_a_failed_project_names_the_project_and_the_reason(): void
    {
        $this->makeUser('bob');
        SpyFleetCommand::$failOn = ['bob'];

        Artisan::call('spy:fleet', ['--project' => 'bob']);

        $this->assertStringContainsString("Project 'bob' failed: bob exploded", Artisan::output());
    }

    public function test_after_all_runs_once_even_when_a_project_failed(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');
        SpyFleetCommand::$failOn = ['alice', 'bob'];

        Artisan::call('spy:fleet', ['--all' => true]);

        $this->assertSame(1, SpyFleetCommand::$afterAllRuns);
    }

    public function test_after_all_does_not_run_when_the_options_name_nothing(): void
    {
        Artisan::call('spy:fleet');

        $this->assertSame(0, SpyFleetCommand::$afterAllRuns);
    }

    /** A script checking the exit code must see a module that was not changed. */
    public function test_the_apache_commands_fail_when_a_project_failed(): void
    {
        $this->makeUser('alice');
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->registerCommand(new FailingApacheModCommand());

        $this->assertSame(1, Artisan::call('spy:apache-mod', ['mod' => 'rewrite', '--all' => true]));
        $this->assertStringContainsString("rewrite exploded for alice", Artisan::output());
    }

    public function test_before_all_runs_ahead_of_every_project(): void
    {
        $this->makeUser('alice');

        $this->assertSame(0, Artisan::call('spy:fleet', ['--all' => true]));
        $this->assertSame([], SpyFleetCommand::$beforeAllSawTouched);
        $this->assertSame(['alice'], SpyFleetCommand::$touched);
    }

    /** A throw before the loop is not a per-project failure: it ends the command. */
    public function test_a_throw_in_before_all_ends_the_command_before_any_project(): void
    {
        $this->makeUser('alice');
        SpyFleetCommand::$beforeAllThrows = true;

        try {
            Artisan::call('spy:fleet', ['--all' => true]);
            $this->fail('Expected the beforeAll exception to escape');
        } catch (\RuntimeException $e) {
            $this->assertSame('before all exploded', $e->getMessage());
        }

        $this->assertSame([], SpyFleetCommand::$touched);
        $this->assertSame(0, SpyFleetCommand::$afterAllRuns);
    }

    /** Every per-project line an operator reads names a project, never a user. */
    public function test_every_per_project_line_says_project(): void
    {
        foreach ([
            [new \App\Console\Commands\Users\Rebuild(), "Rebuilding project 'alice'...", '  Finished rebuilding project.'],
            [new \App\Console\Commands\Users\FixDomains(), "Fixing domains for project 'alice'...", '  Finished fixing domains for the project.'],
            [new \App\Console\Commands\Users\RebuildDomains(), "Rebuilding domains for project 'alice'...", '  Finished.'],
            [new \App\Console\Commands\Users\AddMissingWwwDomainAliases(), "Adding www. aliases for project 'alice'...", '  Finished.'],
            [new \App\Console\Commands\Users\RebuildQuotas(), "Rebuilding quota for project 'alice'...", '  Finished.'],
            [new \App\Console\Commands\Apache\EnableMod(), "Enabling mod 'rewrite' for project 'alice'...", '  Mod enabled.'],
            [new \App\Console\Commands\Apache\DisableMod(), "Disabling mod 'rewrite' for project 'alice'...", '  Mod disabled.'],
        ] as [$command, $progress, $finished]) {
            $command->setLaravel($this->app);
            $arguments = ['--project' => 'alice'];
            if ($command->getDefinition()->hasArgument('mod')) {
                $arguments['mod'] = 'rewrite';
            }
            $input = new \Symfony\Component\Console\Input\ArrayInput($arguments, $command->getDefinition());
            (new \ReflectionProperty($command, 'input'))->setValue($command, $input);

            $user = new User();
            $user->username = 'alice';
            $call = fn (string $m) => (new \ReflectionMethod($command, $m))->invoke($command, $user);

            $this->assertSame($progress, $call('progress'));
            $this->assertSame($finished, $call('finished'));
        }
    }

    /** A long run must not recreate the account of a project deleted after the list was read. */
    public function test_a_project_deleted_while_the_run_goes_is_skipped_and_said_so(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');
        $this->makeUser('carol');
        SpyFleetCommand::$deletes = ['alice' => 'bob'];

        $exit = Artisan::call('spy:fleet', ['--all' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertSame(['alice', 'carol'], SpyFleetCommand::$touched);
        $this->assertStringContainsString("Skipping 'bob': the project no longer exists.", $output);
        $this->assertStringNotContainsString("Touching 'bob'", $output);
    }

    /** The project the run read is the one it acts on, never a newer one that took its name. */
    public function test_a_project_replaced_under_its_name_while_the_run_goes_is_skipped(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');
        SpyFleetCommand::$deletes = ['alice' => 'bob'];
        SpyFleetCommand::$recreateDeleted = true;

        Artisan::call('spy:fleet', ['--all' => true]);

        $this->assertSame(['alice'], SpyFleetCommand::$touched);
        $this->assertStringContainsString("Skipping 'bob'", Artisan::output());
    }

    public function test_a_command_that_excludes_deploys_holds_the_projects_deploy_lock_for_its_turn(): void
    {
        $this->makeUser('alice');
        $this->makeUser('bob');
        SpyFleetCommand::$excludesDeploys = true;
        $deploy = DeployLock::acquireFor('bob', DeployLock::HOLDER_BACKUP);

        try {
            $this->assertSame(1, Artisan::call('spy:fleet', ['--all' => true]));
        } finally {
            $deploy->release();
        }

        $this->assertSame(['alice' => true], SpyFleetCommand::$heldLock);
        $this->assertFalse(DeployLock::heldByThisProcess('alice'));
        $this->assertStringContainsString("Project 'bob' failed: A backup is already running for this user.", Artisan::output());
    }

    public function test_only_the_commands_that_restart_or_rewrite_a_deployed_app_exclude_deploys(): void
    {
        foreach ([[new InstallOnceCommand, true], [new MoveToTenantNetwork, true], [new SpyFleetCommand, false]] as [$command, $excludes]) {
            $this->assertSame($excludes, (new \ReflectionMethod($command, 'excludesDeploys'))->invoke($command));
        }
    }

    public function test_no_projects_at_all_is_a_clean_run(): void
    {
        $this->assertSame(0, Artisan::call('spy:fleet', ['--all' => true]));
        $this->assertSame([], SpyFleetCommand::$touched);
        $this->assertSame(1, SpyFleetCommand::$afterAllRuns);
    }
}

/** @internal */
class SpyFleetCommand extends ProjectFleetCommand
{
    /** @var list<string> */
    public static array $touched = [];

    public static int $afterAllRuns = 0;

    /** @var list<string> */
    public static array $failOn = [];

    public static bool $beforeAllThrows = false;

    /** @var array<string, string> touching the key deletes the project named by the value */
    public static array $deletes = [];

    public static bool $recreateDeleted = false;

    public static bool $excludesDeploys = false;

    /** @var array<string, bool> whether each touched project's deploy lock was held */
    public static array $heldLock = [];

    /** @var ?list<string> what had been touched when beforeAll() ran */
    public static ?array $beforeAllSawTouched = null;

    protected $signature = 'spy:fleet' . ProjectOptions::SIGNATURE;

    protected $description = 'Test double for the fleet command base.';

    protected function progress(User $user): string
    {
        return "Touching '{$user->username}'...";
    }

    protected function excludesDeploys(): bool
    {
        return self::$excludesDeploys;
    }

    protected function applyTo(User $user): void
    {
        self::$heldLock[$user->username] = DeployLock::heldByThisProcess($user->username);
        if (in_array($user->username, self::$failOn, true)) {
            throw new \RuntimeException("{$user->username} exploded");
        }

        self::$touched[] = $user->username;
        $this->deleteBehindTheRun($user->username);
    }

    private function deleteBehindTheRun(string $touched): void
    {
        $doomed = self::$deletes[$touched] ?? null;
        if ($doomed === null) {
            return;
        }
        User::findByUsernameOrFail($doomed)->delete();
        if (self::$recreateDeleted) {
            User::make(['username' => $doomed, 'domain' => $doomed . '.example.test', 'details' => []])->save();
        }
    }

    protected function beforeAll(): void
    {
        self::$beforeAllSawTouched = self::$touched;
        if (self::$beforeAllThrows) {
            throw new \RuntimeException('before all exploded');
        }
    }

    protected function afterAll(): void
    {
        self::$afterAllRuns++;
    }
}

/** @internal */
class FailingApacheModCommand extends \App\Console\Commands\Apache\ApacheModCommand
{
    protected $signature = 'spy:apache-mod {mod}' . ProjectOptions::SIGNATURE;

    protected function doing(): string
    {
        return 'Enabling';
    }

    protected function done(): string
    {
        return 'enabled';
    }

    protected function applyMod(User $user, string $mod): void
    {
        throw new \RuntimeException("{$mod} exploded for {$user->username}");
    }
}
