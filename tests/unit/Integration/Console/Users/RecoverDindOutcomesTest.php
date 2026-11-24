<?php

namespace Tests\Integration\Console\Users;

use App\Console\Commands\Users\RecoverDind;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** `project:dind:recover`: its refusals, a recovery the broker reports as failed, and the detect and all-stuck runs. */
class RecoverDindOutcomesTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->makeUser('alice', ['template' => 'dind']);
        ScriptedRecoverDind::$answer = [0, ''];
        ScriptedRecoverDind::$stderr = '';
        ScriptedRecoverDind::$argv = [];
        ScriptedRecoverDind::$rebuildFails = false;
        $this->app[Kernel::class]->registerCommand(new ScriptedRecoverDind);
    }

    public function test_a_target_is_required(): void
    {
        $this->artisan('project:dind:recover')
            ->expectsOutput('One of --project=, --all-stuck, or --detect is required.')
            ->assertExitCode(1);

        $this->assertSame([], ScriptedRecoverDind::$argv);
    }

    public function test_an_unknown_project_is_refused(): void
    {
        $this->artisan('project:dind:recover --project=nobody')
            ->expectsOutput('Invalid username')
            ->assertExitCode(1);
    }

    public function test_a_failed_recovery_answers_the_brokers_exit_code(): void
    {
        ScriptedRecoverDind::$answer = [3, "inner docker did not come back\n"];

        $this->artisan('project:dind:recover --project=alice')
            ->expectsOutput('Recovery failed with exit code 3')
            ->assertExitCode(3);
    }

    public function test_detect_and_all_stuck_ask_the_broker_and_rebuild_nothing(): void
    {
        $this->artisan('project:dind:recover --detect')->assertExitCode(0);
        $this->artisan('project:dind:recover --all-stuck --wipe-inner')->assertExitCode(0);

        $this->assertCount(2, ScriptedRecoverDind::$argv);
        $this->assertStringContainsString('detectStuckDind', implode(' ', ScriptedRecoverDind::$argv[0]));
        $this->assertStringContainsString('recoverStuckDind', implode(' ', ScriptedRecoverDind::$argv[1]));
    }

    public function test_detect_for_a_project_shows_only_its_own_line_and_a_stuck_one_is_no_failure(): void
    {
        $this->makeUser('bob', ['template' => 'dind']);
        ScriptedRecoverDind::$answer = [1, "[recover-sysbox-dind] scanning sysbox containers (host D=0)\nOK    bob\nSTUCK alice\n"];

        $this->artisan('project:dind:recover --detect --project=alice')
            ->expectsOutput('STUCK alice')
            ->expectsOutput('1 stuck.')
            ->doesntExpectOutputToContain('bob')
            ->doesntExpectOutputToContain('Recovery failed')
            ->assertExitCode(0);
        $this->artisan('project:dind:recover --detect')
            ->expectsOutput('OK    bob')
            ->expectsOutput('1 stuck.')
            ->assertExitCode(0);
    }

    public function test_detect_for_a_project_without_a_container_says_how_to_bring_it_back(): void
    {
        ScriptedRecoverDind::$answer = [0, "OK    bob\n"];

        $this->artisan('project:dind:recover --detect --project=alice')
            ->expectsOutput('`alice` has no account container on this host: pae project:dind:recover --project=alice --recreate brings it back from its compose file.')
            ->assertExitCode(1);
    }

    public function test_a_recovery_of_a_project_without_a_container_says_recreate_brings_it_back(): void
    {
        ScriptedRecoverDind::$answer = [1, ''];
        ScriptedRecoverDind::$stderr = "[recover-sysbox-dind] ERROR: container not found: alice\n";

        $this->artisan('project:dind:recover --project=alice')
            ->expectsOutput('Recovery failed with exit code 1')
            ->expectsOutput('`alice` has no account container on this host: pae project:dind:recover --project=alice --recreate brings it back from its compose file.')
            ->assertExitCode(1);
    }

    public function test_a_recovery_without_recreate_says_the_account_is_down_and_how_to_bring_it_back(): void
    {
        ScriptedRecoverDind::$answer = [0, "[recover-sysbox-dind] done alice (D=0)\n"];

        $this->artisan('project:dind:recover --project=alice')
            ->expectsOutput("`alice`'s account container was removed, so its sites are down until it is recreated: pae project:dind:recover --project=alice --recreate")
            ->assertExitCode(0);
    }

    public function test_a_rebuild_that_fails_after_a_recreate_is_only_a_warning(): void
    {
        ScriptedRecoverDind::$answer = [0, "[recover-sysbox-dind] done alice (D=0)\n"];
        ScriptedRecoverDind::$rebuildFails = true;

        $this->artisan('project:dind:recover --project=alice --recreate')
            ->expectsOutput('Rebuilding project `alice` config...')
            ->expectsOutput('Container recovered but rebuild failed: compose template missing')
            ->assertExitCode(0);
    }
}

/** @internal A recovery whose broker answers with a scripted exit code and output, and starts nothing. */
class ScriptedRecoverDind extends RecoverDind
{
    /** @var array{0: int, 1: string} */
    public static array $answer = [0, ''];

    public static string $stderr = '';

    /** @var list<list<string>> */
    public static array $argv = [];

    public static bool $rebuildFails = false;

    protected function recoveryProcess(array $argv): Process
    {
        self::$argv[] = $argv;
        [$code, $output] = self::$answer;

        return new class($code, $output, self::$stderr) extends Process
        {
            public function __construct(private int $code, private string $stdout, private string $stderr)
            {
                parent::__construct(['true']);
            }

            public function run(?callable $callback = null, array $env = []): int
            {
                $callback !== null && $callback(Process::OUT, $this->stdout);
                $callback !== null && $this->stderr !== '' && $callback(Process::ERR, $this->stderr);

                return $this->code;
            }

            public function getExitCode(): ?int
            {
                return $this->code;
            }

            public function getOutput(): string
            {
                return $this->stdout;
            }
        };
    }

    protected function rebuild(User $user): void
    {
        if (self::$rebuildFails) {
            throw new \RuntimeException('compose template missing');
        }
    }
}
