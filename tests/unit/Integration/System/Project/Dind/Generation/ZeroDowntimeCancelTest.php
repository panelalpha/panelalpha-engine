<?php

namespace Tests\Integration\System\Project\Dind\Generation;

use App\Exceptions\DeployCancelledException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\ProxyRule;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\Generation\GenerationState;
use App\System\Project\Dind\Generation\RouteSwitch;
use App\System\Project\Dind\Generation\ZeroDowntimeRedeploy;
use App\System\Project\Dind\ShellOperations;
use App\System\Services\Webserver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;
use Tests\Support\AccountStack;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A deploy-cancel answered after a zero-downtime redeploy had moved traffic marked the deploy cancelled while the new
 * version served and the previous one was replaced. The switch and a cancel exclude each other: a cancel first keeps
 * the running version, a cancel after is refused.
 */
class ZeroDowntimeCancelTest extends TestCase
{
    private const PAGE = '<html><title>v1</title></html>';

    private const NEXT_PORT = 32768;

    private string $username = '';

    private ?DeployLogger $logger = null;

    /** @var list<string> */
    private array $ran = [];

    /** The cancel arrives while the copy is probed, the last step before traffic moves. */
    private bool $cancelWhileProbing = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->username = 'switch-' . bin2hex(random_bytes(6));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('proxy_rules', function (Blueprint $table) {
            $table->id();
            $table->string('owner_scope')->default('user');
            $table->string('username')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('transport');
            $table->string('listen_ip')->nullable()->default('*');
            $table->unsignedInteger('listen_port');
            $table->string('server_name')->nullable();
            $table->string('upstream_host');
            $table->unsignedInteger('upstream_port');
            $table->string('upstream_protocol')->nullable();
            $table->boolean('is_generated')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('domain')->index();
            $table->string('type');
            $table->json('details')->nullable();
            $table->timestamps();
        });
        ProxyRule::create([
            'owner_scope' => 'user', 'username' => $this->username, 'enabled' => true,
            'transport' => 'http', 'listen_ip' => '*', 'listen_port' => 80, 'server_name' => $this->username . '.test',
            'upstream_host' => $this->username, 'upstream_port' => 3000, 'upstream_protocol' => 'http', 'is_generated' => false,
        ]);
        $this->logger = DeployLogger::start($this->username);
        $this->logger->stage(DeployLogger::STAGE_RUNNING);
        Carbon::setTestNow(Carbon::create(2026, 10, 5, 12));
        Sleep::fake(syncWithCarbon: true);
    }

    protected function tearDown(): void
    {
        $this->logger = null;
        gc_collect_cycles();
        DeployLogger::deleteUserLogs($this->username);
        Schema::dropIfExists('domains');
        Schema::dropIfExists('proxy_rules');
        parent::tearDown();
    }

    public function test_a_cancel_after_the_switch_is_refused_and_the_deploy_goes_on(): void
    {
        $swap = ZeroDowntimeRedeploy::plan($this->project());
        $this->assertInstanceOf(ZeroDowntimeRedeploy::class, $swap);
        $this->assertSame(ZeroDowntimeRedeploy::SWITCHED, $swap->begin());
        $this->assertSame(self::NEXT_PORT, $this->rulePort(), 'traffic is on the new version');

        $result = DeployLogger::requestCancel($this->username);

        $this->assertFalse($result['cancelled'], 'the previous version no longer serves, so the cancel is refused');
        $this->assertNull($result['pid']);
        $this->assertNotNull($this->logger);
        $this->assertFalse($this->logger->isCancelled());
        $this->assertTrue($this->logger->isRunning());
    }

    public function test_a_cancel_before_the_switch_keeps_traffic_on_the_running_version(): void
    {
        $swap = ZeroDowntimeRedeploy::plan($this->project());
        $this->assertInstanceOf(ZeroDowntimeRedeploy::class, $swap);
        $this->cancelWhileProbing = true;

        try {
            $swap->begin();
            $this->fail('a cancelled deploy must not move traffic');
        } catch (DeployCancelledException) {
        }

        $this->assertSame(3000, $this->rulePort(), 'the site stays on the running version');
        $this->assertRan('files.removeIfExists -- /home/u/.panelalpha-next-generation.yml');
        $this->assertNull((new GenerationState($this->username))->get(GenerationState::NEXT));
    }

    private function rulePort(): int
    {
        return (int) ProxyRule::query()->where('username', $this->username)->value('upstream_port');
    }

    private function project(): Dind
    {
        $webserver = $this->createStub(Webserver::class);
        $webserver->method('getCurrentWebserver')->willReturn(RouteSwitch::WEBSERVER);
        $process = $this->createStub(Process::class);
        $process->method('getExitCode')->willReturn(0);
        $system = $this->createStub(System::class);
        $system->method('webserver')->willReturn($webserver);
        $system->method('exec')->willReturnCallback(fn (string|array $cmd): string => $this->account(is_array($cmd) ? $cmd : [$cmd]));
        $system->method('runProcessWithCallbacks')->willReturn($process);

        $user = $this->createStub(User::class);
        $user->method('getAppPort')->willReturn(3000);
        $user->method('getDetails')->willReturn([]);
        $user->method('getDeployStrategy')->willReturn('dockerfile');
        $user->method('getMainDomain')->willReturn(null);
        $user->method('getChownString')->willReturn('1000:1000');

        $project = $this->createStub(Dind::class);
        $project->method('username')->willReturn($this->username);
        $project->method('system')->willReturn($system);
        $project->method('userModel')->willReturn($user);
        $project->method('composeFilePath')->willReturn('/home/u/docker-compose.yml');
        $project->method('homeDirPath')->willReturn('/home/u');
        $project->method('userAppDirPath')->willReturn('/home/u/project');
        $project->method('userAppCompose')->willReturnCallback(fn () => AccountStack::compose($this->username));
        $project->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($project));
        $project->method('accountDaemon')->willReturnCallback(fn (): AccountDaemon => new AccountDaemon($project));
        $project->method('userAppComposeProjectName')->willReturn('project');

        return $project;
    }

    /** @param list<string> $argv */
    private function account(array $argv): string
    {
        $line = AccountStack::bareLine($argv) ?: implode(' ', $argv);
        $this->ran[] = $line;
        if (preg_match('/for port in (\d+); do/', $line, $m) === 1) {
            $port = (int) $m[1];
            if ($this->cancelWhileProbing && $port === self::NEXT_PORT) {
                $this->cancelWhileProbing = false;
                $this->assertTrue(DeployLogger::requestCancel($this->username)['cancelled']);
            }
            $body = $port === 3000 ? self::PAGE : self::PAGE;

            return "{$port}\thttp\t200 0.002\t\t" . base64_encode($body) . "\t/\n";
        }
        if (str_contains($line, "'config' '--format' 'json'")) {
            return (string) json_encode([
                'name' => 'project',
                'services' => ['app' => [
                    'build' => ['context' => '/home/u/project'],
                    'ports' => [['mode' => 'ingress', 'target' => 3000, 'published' => '3000', 'protocol' => 'tcp']],
                ]],
            ]);
        }

        return match (true) {
            preg_match('/account-docker\.listContainers .*label com\.docker\.compose\.project=project(?: |$)/', $line) === 1 => '[{"Id":"old1","Names":["/project-app-1"]}]',
            str_ends_with($line, 'label com.docker.compose.project=project-next') => '[{"Id":"next1"}]',
            str_contains($line, 'account-docker.listContainers') && str_contains($line, 'label com.docker.compose.service=app') => '[{"Id":"next1"}]',
            str_contains($line, 'account-docker.containers') => (string) json_encode([self::running(str_ends_with($line, ' next1'))]),
            str_contains($line, 'account-docker.logTail') => "booting v2\n",
            str_contains($line, 'docker inspect') => "running 0 0\n",
            default => '',
        };
    }

    /** @return array<string, mixed> a running container's inspect; the copy publishes 3000 on NEXT_PORT */
    private static function running(bool $copy): array
    {
        return [
            'State' => ['Status' => 'running', 'ExitCode' => 0],
            'RestartCount' => 0,
            'NetworkSettings' => ['Ports' => $copy ? ['3000/tcp' => [['HostIp' => TestNetwork::ANY, 'HostPort' => (string) self::NEXT_PORT]]] : []],
        ];
    }

    private function assertRan(string $needle): void
    {
        $this->assertNotEmpty(array_filter($this->ran, static fn (string $l): bool => str_contains($l, $needle)), "ran: {$needle}");
    }
}
