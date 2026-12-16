<?php

namespace Tests\Integration\System\Project\Dind\Generation;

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
 * When the zero-downtime route switch throws and the undo throws too, some
 * rules may still point at the copy's port. The copy and NEXT, with the rule
 * ids actually left there, must be kept for the sweep -- discarding both would
 * leave the site answering 502 on a port nothing listens on.
 */
class ZeroDowntimeFailedSwitchTest extends TestCase
{
    private const PAGE = '<html><title>v1</title></html>';

    private const NEXT_PORT = 32768;

    private string $username = '';

    private ?DeployLogger $logger = null;

    /** @var list<string> */
    private array $ran = [];

    /** Every reload throws, so the switch and its undo both fail. */
    private bool $reloadFails = false;

    /** The webserver service {@see Webserver::routingProxyDown()} names, once $downAfter of its calls have answered. */
    private ?string $proxyDown = null;

    private int $downAfter = 0;

    private int $proxyChecks = 0;

    private bool $changeRunning = false;

    private int $reloads = 0;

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

    public function test_a_failed_switch_whose_undo_fails_keeps_the_copy_and_the_next_state(): void
    {
        $this->reloadFails = true;

        $swap = ZeroDowntimeRedeploy::plan($this->project());
        $this->assertInstanceOf(ZeroDowntimeRedeploy::class, $swap);
        $result = $swap->begin();

        $this->assertIsArray($result);
        $this->assertTrue($result[ZeroDowntimeRedeploy::COPY_KEPT]);
        $this->assertSame(1, $result['exit_code']);
        $this->assertNotRan('account-docker.removeContainers');
        $this->assertNotRan('files.removeIfExists -- /home/u/.panelalpha-next-generation.yml');

        $next = (new GenerationState($this->username))->get(GenerationState::NEXT);
        $this->assertNotNull($next, 'NEXT is kept for the sweep to repair from');
        $this->assertSame($this->servedCopyRoute(), $next['routes']);
        $this->assertNotEmpty($next['rules'], 'the rule ids left on the copy port are recorded');
    }

    public function test_a_webserver_change_under_way_replaces_in_place_before_a_copy_starts(): void
    {
        $this->changeRunning = true;

        $this->assertNull(ZeroDowntimeRedeploy::plan($this->project()));

        $this->assertContains('[info] Replacing the running app in place, not beside it: a webserver change is under way and replaces the webserver\'s containers, so no route can be moved now', $this->lines());
        $this->assertNotRan('project-next');
        $this->assertSame(0, $this->reloads);
    }

    public function test_an_internal_proxy_that_is_down_replaces_in_place_before_a_copy_starts(): void
    {
        $this->proxyDown = 'sites-proxy';

        $this->assertNull(ZeroDowntimeRedeploy::plan($this->project()));

        $this->assertContains('[info] Replacing the running app in place, not beside it: the webserver\'s sites-proxy service is not running, so no route can be moved now; the site\'s rules stay on the app\'s own port', $this->lines());
        $this->assertNotRan('project-next');
    }

    /** sites-proxy gone once the copy answers: the redeploy finishes in place instead of failing the switch and its undo. */
    public function test_a_proxy_gone_once_the_copy_answers_replaces_in_place_and_leaves_the_rules(): void
    {
        $this->proxyDown = 'sites-proxy';
        $this->downAfter = 1;
        $this->reloadFails = true;

        $swap = ZeroDowntimeRedeploy::plan($this->project());
        $this->assertInstanceOf(ZeroDowntimeRedeploy::class, $swap);

        $this->assertSame(ZeroDowntimeRedeploy::IN_PLACE, $swap->begin());
        $this->assertSame(0, $this->reloads, 'no reload of a webserver that is not running');
        $this->assertSame([3000], ProxyRule::query()->pluck('upstream_port')->map(static fn ($p): int => (int) $p)->all());
        $this->assertNull((new GenerationState($this->username))->get(GenerationState::NEXT), 'the copy is discarded, nothing is left for the sweep');
        $this->assertContains('[warn] Replacing the running app in place after all: the webserver\'s sites-proxy service is not running, so no route can be moved now; the site\'s rules stay on the app\'s own port', $this->lines());
    }

    /** @return list<string> the deploy log, as "[level] message" */
    private function lines(): array
    {
        return array_map(
            static fn (array $line): string => "[{$line['level']}] {$line['msg']}",
            DeployLogger::forDeploy($this->username, $this->logger->getDeployId())->tail(500)
        );
    }

    /** @return array<int, int> */
    private function servedCopyRoute(): array
    {
        return [3000 => self::NEXT_PORT];
    }

    private function project(): Dind
    {
        $webserver = $this->createStub(Webserver::class);
        $webserver->method('getCurrentWebserver')->willReturn(RouteSwitch::WEBSERVER);
        $webserver->method('isChangeWebserverScriptRunning')->willReturnCallback(fn (): bool => $this->changeRunning);
        $webserver->method('routingProxyDown')->willReturnCallback(fn (): ?string => $this->proxyChecks++ >= $this->downAfter ? $this->proxyDown : null);
        $failingReload = function (): void {
            $this->reloads++;
            if ($this->reloadFails) {
                throw new \RuntimeException('nginx: [emerg] could not be reloaded');
            }
        };
        $webserver->method('reload')->willReturnCallback($failingReload);
        $webserver->method('reloadRouting')->willReturnCallback($failingReload);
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

    private function assertNotRan(string $needle): void
    {
        $this->assertEmpty(array_filter($this->ran, static fn (string $l): bool => str_contains($l, $needle)), "did not run: {$needle}");
    }
}
