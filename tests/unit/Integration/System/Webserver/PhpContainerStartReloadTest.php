<?php

namespace Tests\Integration\System\Webserver;

use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\PhpContainerStartReload;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * (Open)LiteSpeed finds an account's lsphp by name only when it loads its configuration, so a PHP container that
 * started since the last check costs one reload; nothing else does.
 */
class PhpContainerStartReloadTest extends TestCase
{
    private const USERS = '/opt/panelalpha/shared-hosting/users';

    /** @var list<array<int, string>> */
    public array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(PhpContainerStartReload::LAST_START_KEY);
    }

    protected function tearDown(): void
    {
        Cache::forget(PhpContainerStartReload::LAST_START_KEY);
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_php_container_started_since_the_last_check_reloads_the_php_server_once(): void
    {
        Cache::forever(PhpContainerStartReload::LAST_START_KEY, PhpContainerStartReload::microseconds('2026-12-08T16:00:00Z'));
        $driver = $this->driver(1);

        $started = $this->reload('openlitespeed', $driver, $this->inspect([
            'alice' => '2026-12-08T16:38:50.123456789Z',
            'bob' => '2026-12-08T15:00:00Z',
            'app' => '2026-12-08T16:39:00Z',
        ]))->run();

        $this->assertSame(['alice'], $started);
        $this->assertSame(PhpContainerStartReload::microseconds('2026-12-08T16:38:50.123456Z'), Cache::get(PhpContainerStartReload::LAST_START_KEY));
    }

    public function test_no_start_since_the_last_check_reloads_nothing(): void
    {
        Cache::forever(PhpContainerStartReload::LAST_START_KEY, PhpContainerStartReload::microseconds('2026-12-08T16:38:50.5Z'));

        $started = $this->reload('litespeed', $this->driver(0), $this->inspect([
            'alice' => '2026-12-08T16:38:50.5Z',
            'bob' => '2026-12-08T15:00:00Z',
        ]))->run();

        $this->assertSame([], $started);
    }

    public function test_the_first_check_reloads_once_and_remembers_the_newest_start(): void
    {
        $started = $this->reload('openlitespeed', $this->driver(1), $this->inspect([
            'alice' => '2026-12-08T16:38:50Z',
            'bob' => '2026-12-08T16:40:00.25Z',
        ]))->run();

        $this->assertSame(['alice', 'bob'], $started);
        $this->assertSame(PhpContainerStartReload::microseconds('2026-12-08T16:40:00.250000Z'), Cache::get(PhpContainerStartReload::LAST_START_KEY));
    }

    public function test_php_on_apache_or_nginx_is_not_looked_at(): void
    {
        $this->assertNull($this->reload('nginx-proxy', $this->driver(0), [])->run());
        $this->assertSame([], $this->ran);
    }

    public function test_a_failed_reload_leaves_the_start_to_the_next_check(): void
    {
        $driver = Mockery::mock(WebserverInterface::class);
        $driver->shouldReceive('reload')->once()->andThrow(new \RuntimeException('lswsctrl failed'));

        try {
            $this->reload('openlitespeed', $driver, $this->inspect(['alice' => '2026-12-08T16:38:50Z']))->run();
            $this->fail('A failed reload was taken for a done one.');
        } catch (\RuntimeException $e) {
            $this->assertSame('lswsctrl failed', $e->getMessage());
        }
        $this->assertNull(Cache::get(PhpContainerStartReload::LAST_START_KEY));
    }

    public function test_docker_start_times_compare_by_their_value_not_their_text(): void
    {
        $this->assertGreaterThan(
            PhpContainerStartReload::microseconds('2026-12-08T16:38:50.1Z'),
            PhpContainerStartReload::microseconds('2026-12-08T16:38:50.12Z'),
        );
        $this->assertSame(
            PhpContainerStartReload::microseconds('2026-12-08T16:38:50Z'),
            PhpContainerStartReload::microseconds('2026-12-08T17:38:50+01:00'),
        );
        $this->assertNull(PhpContainerStartReload::microseconds('0001-01-01T00:00:00Z'));
        $this->assertNull(PhpContainerStartReload::microseconds('yesterday'));
    }

    /**
     * @param  array<string, string>  $starts  account => StartedAt
     * @return list<Process> the answers to `docker ps` and `docker inspect`
     */
    private function inspect(array $starts): array
    {
        $lines = '';
        foreach ($starts as $name => $startedAt) {
            $lines .= "/{$name}\tsysbox-runc\t".self::USERS."/{$name}\t{$startedAt}\t\"\"\n";
        }

        return [FakeProcess::ok(implode("\n", array_keys($starts))."\n"), FakeProcess::ok($lines)];
    }

    private function driver(int $reloads): WebserverInterface&MockInterface
    {
        $driver = Mockery::mock(WebserverInterface::class);
        $driver->shouldReceive('reload')->times($reloads);

        return $driver;
    }

    /**
     * @param  list<Process>  $answers
     */
    private function reload(string $phpServing, WebserverInterface $driver, array $answers): PhpContainerStartReload
    {
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('phpServingWebserver')->andReturn($phpServing);
        $webserver->shouldReceive('isChangeWebserverScriptRunning')->andReturn(false);
        $webserver->shouldReceive('phpServerDriver')->andReturn($driver);

        $test = $this;
        $system = new class($test, $webserver, $answers) extends System
        {
            /** @param list<Process> $answers */
            public function __construct(private readonly PhpContainerStartReloadTest $test, private readonly Webserver $webserver, private array $answers) {}

            public function webserver(): Webserver
            {
                return $this->webserver;
            }

            public function projectDirPath(?string $username = null): string
            {
                return '/opt/panelalpha/shared-hosting/users/'.$username;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->test->ran[] = is_array($cmd) ? $cmd : [$cmd];

                return array_shift($this->answers) ?? FakeProcess::failed('unexpected: '.(is_array($cmd) ? (string) LocalRoot::action($cmd) : $cmd));
            }
        };

        // "app" is a container project; every other name is PHP hosting.
        return new PhpContainerStartReload($system, static fn (string $username): bool => $username !== 'app');
    }
}
