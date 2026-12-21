<?php

namespace Tests\Integration\Deploy\Telemetry;

use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\Telemetry\CheckoutFacts;
use App\Lib\Deploy\Telemetry\TelemetryFields;
use App\System;
use App\System\Privileged;
use App\System\Privileged\RootAccountContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingSystem;
use Tests\TestCase;

/**
 * The checkout facts a report carries: read by git run as the account where the project's own code runs, a classic
 * project's container or a DinD account's, never on the host; nothing when it cannot run there.
 */
class TelemetryFieldsCheckoutTest extends TestCase
{
    use InMemoryDatabase;

    private string $home;

    /** @var list<array<int, string>|string> */
    public array $commands = [];

    public bool $stopped = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->home = sys_get_temp_dir().'/pa-telemetry-home-'.bin2hex(random_bytes(4));
        mkdir($this->home.'/project/.git', 0777, true);
        $test = $this;
        $this->app->instance(System::class, new class($test, $this->home) extends RecordingSystem
        {
            public function __construct(private readonly TelemetryFieldsCheckoutTest $test, private readonly string $home) {}

            public function projectHomeDirPath(string $username): string
            {
                return $this->home;
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return $this->test->gitAnswers($cmd);
            }
        });
    }

    protected function tearDown(): void
    {
        rmdir($this->home.'/project/.git');
        rmdir($this->home.'/project');
        rmdir($this->home);
        parent::tearDown();
    }

    /** @param string|list<string> $cmd */
    public function gitAnswers(string|array $cmd): string
    {
        $this->commands[] = $cmd;
        if ($this->stopped) {
            throw new DockerErrorException('container alice is not running');
        }
        $command = is_array($cmd) ? implode(' ', RootAccountContainer::commandOf($cmd)) : $cmd;

        return match (true) {
            str_contains($command, '--is-inside-work-tree') => "true\n",
            str_contains($command, '--is-shallow-repository') => "false\n",
            default => throw new \RuntimeException('not a repository answer'),
        };
    }

    public function test_a_classic_checkout_is_read_in_the_projects_container_as_its_uid_and_gid(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1002]);
        $dir = $this->home.'/project';

        $checkout = (new TelemetryFields('alice'))->checkout();

        $this->assertTrue($checkout['present']);
        $this->assertFalse($checkout['shallow']);
        $this->assertNull($checkout['commit']);
        $this->assertSame(
            Privileged::accountContainer('alice')->exec(CheckoutFacts::command(CheckoutFacts::IS_WORK_TREE, $dir), '1001:1002'),
            $this->commands[0],
        );
        $this->assertSame(
            Privileged::accountContainer('alice')->exec(CheckoutFacts::command(CheckoutFacts::IS_SHALLOW, $dir), '1001:1002'),
            $this->commands[4],
        );
    }

    public function test_a_dind_checkout_is_read_in_the_account_container_through_the_accounts_shell(): void
    {
        $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1002]);
        $dir = $this->home.'/project';
        $read = implode(' ', array_map('escapeshellarg', CheckoutFacts::command(CheckoutFacts::IS_WORK_TREE, $dir)));

        $this->assertTrue((new TelemetryFields('alice'))->checkout()['present']);

        $this->assertSame(
            Privileged::accountContainer('alice')->exec(['su', '-s', '/bin/bash', 'alice', '-c', $read]),
            $this->commands[0],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        yield 'classic' => ['wordpress'];
        yield 'dind' => ['dind'];
    }

    #[DataProvider('templates')]
    public function test_no_checkout_read_is_a_host_or_account_action(string $template): void
    {
        $this->makeUser('alice', ['template' => $template, 'UID' => 1001, 'GID' => 1002]);

        (new TelemetryFields('alice'))->checkout();

        $this->assertCount(5, $this->commands);
        foreach ($this->commands as $cmd) {
            $this->assertIsArray($cmd);
            $this->assertNotContains('--host', $cmd);
            $this->assertSame('account-container.exec', LocalRoot::action($cmd));
        }
    }

    #[DataProvider('templates')]
    public function test_a_stopped_container_reports_no_checkout_and_the_rest_of_the_report_stands(string $template): void
    {
        $this->makeUser('alice', ['template' => $template, 'UID' => 1001, 'GID' => 1002]);
        $this->stopped = true;
        $fields = new TelemetryFields('alice');

        $this->assertSame(['present' => false], $fields->checkout());
        $this->assertCount(1, $this->commands);
        $this->assertSame($this->home.'/project', $fields->projectDir());
        $this->assertNotNull($fields->user());
    }

    public function test_a_classic_account_without_ids_runs_no_git_and_reports_no_checkout(): void
    {
        $this->makeUser('alice', ['template' => 'wordpress']);

        $this->assertSame(['present' => false], (new TelemetryFields('alice'))->checkout());
        $this->assertSame([], $this->commands);
    }

    public function test_the_project_directory_is_the_accounts_home_project(): void
    {
        $this->assertSame($this->home.'/project', (new TelemetryFields('alice'))->projectDir());
    }
}
