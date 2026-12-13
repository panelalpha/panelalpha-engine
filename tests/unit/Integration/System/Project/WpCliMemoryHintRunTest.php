<?php

namespace Tests\Integration\System\Project;

use App\Models\Domain;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\WordPressCli;
use App\System\Project\PhpHosting;
use App\System\Project\WpCliMemoryHint;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A WP-CLI run that exits 137 reads its account container's memory and says why it was killed, on PHP hosting and on
 * container projects; any other exit, or a read that fails, leaves the result as it was.
 */
class WpCliMemoryHintRunTest extends TestCase
{
    private const LIMIT_REACHED = "[id]\nboot-1\n4711\n[v2 memory.events]\nmax 9\noom 1\noom_kill 1\n[v2 memory.max]\n536870912\n[v2 memory.peak]\n536866816\n";

    private const SERVER_KILL = "[id]\nboot-1\n4711\n[v2 memory.events]\nmax 9\noom 1\noom_kill 2\n[v2 memory.max]\n536870912\n[v2 memory.peak]\n536866816\n";

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, 'openlitespeed');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        if ($this->tmp !== '') {
            (new Process(['rm', '-rf', $this->tmp]))->run();
        }
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_kill_at_the_projects_limit_is_named_once_then_a_later_kill_below_it_names_the_server(): void
    {
        $host = new MemoryHintHost([FakeProcess::of(137, '', "Killed\n"), FakeProcess::ok(self::LIMIT_REACHED)]);

        $result = $this->phpHosting($host)->phpRuntime()->runWpCli(['plugin', 'update', '--all']);

        $this->assertSame(137, $result['exit_code']);
        $this->assertSame(
            "Killed\n".WpCliMemoryHint::describe(true, true, 512, 511)."\n",
            $result['stderr'],
        );
        $this->assertSame('account-container.exec', LocalRoot::action($host->commands[1]));
        $this->assertSame(['sh', '-c', WpCliMemoryHint::SCRIPT], LocalRoot::inAccount($host->commands[1]));

        // The same counters again: that kill was already reported.
        $host->answers = [FakeProcess::of(137, '', "Killed\n"), FakeProcess::ok(self::LIMIT_REACHED)];
        $again = $this->phpHosting($host)->phpRuntime()->runWpCli(['plugin', 'update', '--all']);
        $this->assertStringContainsString('recorded no out-of-memory kill', $again['stderr']);

        // One more kill, the limit count unchanged: the server ran out.
        $host->answers = [FakeProcess::of(137, '', "Killed\n"), FakeProcess::ok(self::SERVER_KILL)];
        $server = $this->phpHosting($host)->phpRuntime()->runWpCli(['plugin', 'update', '--all']);
        $this->assertStringContainsString('the server ran out of memory', $server['stderr']);
    }

    public function test_a_container_started_again_starts_its_counters_again(): void
    {
        $host = new MemoryHintHost([FakeProcess::of(137, '', ''), FakeProcess::ok(self::LIMIT_REACHED)]);
        $this->phpHosting($host)->phpRuntime()->runWpCli(['core', 'update']);

        $host->answers = [FakeProcess::of(137, '', ''), FakeProcess::ok(str_replace('4711', '9000', self::LIMIT_REACHED))];
        $result = $this->phpHosting($host)->phpRuntime()->runWpCli(['core', 'update']);

        $this->assertSame(WpCliMemoryHint::describe(true, true, 512, 511)."\n", $result['stderr']);
    }

    public function test_other_exit_codes_read_nothing(): void
    {
        $host = new MemoryHintHost([FakeProcess::of(1, 'out', 'Error: nope')]);

        $result = $this->phpHosting($host)->phpRuntime()->runWpCli(['plugin', 'get', 'nope']);

        $this->assertSame(['stdout' => 'out', 'stderr' => 'Error: nope', 'exit_code' => 1], $result);
        $this->assertCount(1, $host->commands);
    }

    public function test_a_read_that_fails_leaves_the_result_as_it_was(): void
    {
        $host = new MemoryHintHost([FakeProcess::of(137, '', "Killed\n"), FakeProcess::failed('no such container')]);

        $result = $this->phpHosting($host)->phpRuntime()->runWpCli(['plugin', 'list']);

        $this->assertSame(['stdout' => '', 'stderr' => "Killed\n", 'exit_code' => 137], $result);
    }

    public function test_a_container_project_reads_its_account_container_too(): void
    {
        $this->tmp = sys_get_temp_dir().'/pa-wpcli-oom-'.bin2hex(random_bytes(4));
        $phar = $this->tmp.'/templates/user/dind/project/'.WordPressCli::ENGINE_PHAR;
        mkdir(dirname($phar), 0777, true);
        file_put_contents($phar, str_repeat('x', 10));
        $host = new MemoryHintDindHost($this->tmp, self::LIMIT_REACHED);

        $result = $this->dind($host)->wordPressCli()->run(['plugin', 'list']);

        $this->assertSame(137, $result['exit_code']);
        $this->assertSame("Killed\n".WpCliMemoryHint::describe(true, true, 512, 511)."\n", $result['stderr']);
        $this->assertSame(['wp', '', '', '0', 'sh', '-c', WpCliMemoryHint::SCRIPT], LocalRoot::values($host->accountReads[0]));
    }

    private function phpHosting(System $host): PhpHosting
    {
        $site = new Domain;
        $site->domain = 'shop.test';
        $site->setDetails(['php_version' => '8.3']);

        $model = Mockery::mock(ModelsUser::class)->makePartial();
        $model->username = 'alice';
        $model->setDetails(['UID' => 1001, 'GID' => 1002, 'memory_limit' => 512]);
        $model->shouldReceive('findDomainByDocumentRoot')->andReturn(null);
        $model->shouldReceive('getMainDomain')->andReturn($site);

        return new PhpHosting(new ProjectAggregate($host, $model));
    }

    private function dind(System $host): Dind
    {
        $model = new ModelsUser;
        $model->username = 'wp';
        $model->setDetails(['template' => 'dind', 'UID' => 1000, 'GID' => 1000]);
        $runtime = (new ProjectAggregate($host, $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }
}

final class MemoryHintHost extends System
{
    /** @var list<string|list<string>> */
    public array $commands = [];

    /** @param  list<Process>  $answers  in the order the commands come */
    public function __construct(public array $answers) {}

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $this->commands[] = $cmd;

        return array_shift($this->answers) ?? FakeProcess::failed('unexpected');
    }
}

/** The account's daemon with one WordPress container whose WP-CLI is killed, and the account container's memory. */
final class MemoryHintDindHost extends System
{
    /** @var list<list<string>> */
    public array $accountReads = [];

    public function __construct(private string $root, private string $memory) {}

    public function engineDirPath(): string
    {
        return $this->root;
    }

    public function projectHomeDirPath(string $username): string
    {
        return $this->root.'/home/'.$username;
    }

    public function projectDirPath(string $username): string
    {
        return $this->root.'/users/'.$username;
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $cmd = array_values((array) $cmd);

        return match (LocalRoot::action($cmd)) {
            'account-docker.listContainers' => (string) json_encode([['Id' => 'wp1', 'Image' => 'wordpress:latest', 'Names' => ['/wp1'], 'Labels' => ['com.docker.compose.service' => 'wordpress']]]),
            default => '',
        };
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $cmd = array_values((array) $cmd);
        if (LocalRoot::action($cmd) === 'account-container.exec') {
            $this->accountReads[] = $cmd;

            return FakeProcess::ok($this->memory);
        }
        $values = LocalRoot::values($cmd);
        $argv = array_slice($values, 5 + 2 * (int) $values[4]);
        // WP-CLI runs under the bounded wrapper: sh -c BOUNDED sh <seconds> php ...
        if (($argv[2] ?? null) === WordPressCli::BOUNDED && ($argv[5] ?? null) === 'php') {
            return FakeProcess::of(137, '', "Killed\n");
        }

        return FakeProcess::ok("/var/www/html\n33:33\n10\n0\n33:33\n");
    }
}
