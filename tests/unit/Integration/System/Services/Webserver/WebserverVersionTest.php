<?php

namespace Tests\Integration\System\Services\Webserver;

use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\System;
use App\System\Services\Webserver\Apache;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\WebserverVersion;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * The version each webserver reports of itself through the broker, how the drivers' details name it, and
 * that a version read is kept while one that could not be read is asked again.
 */
class WebserverVersionTest extends TestCase
{
    private const NGINX = "nginx version: nginx/1.31.9\n";

    private const HTTPD = "Server version: Apache/2.4.67 (Unix)\nServer built:   2026-07-10T09:41:22\n";

    public function test_nginx_is_read_off_its_version_line(): void
    {
        $host = $this->host(['compose.nginxVersion' => self::NGINX]);

        $this->assertSame('1.31.9', (new WebserverVersion($host))->nginx());
        $this->assertSame(['compose.nginxVersion'], $host->asked);
    }

    public function test_apache_is_read_off_its_server_version_line(): void
    {
        $host = $this->host(['compose.apacheVersion' => self::HTTPD]);

        $this->assertSame('2.4.67', (new WebserverVersion($host))->apache());
        $this->assertSame(['compose.apacheVersion'], $host->asked);
    }

    public function test_litespeed_is_the_first_line_of_its_version_file(): void
    {
        $host = $this->host(['compose.litespeedVersion' => "\n6.3.5\n"]);

        $this->assertSame('6.3.5', (new WebserverVersion($host))->litespeed('litespeed'));
    }

    public function test_a_webserver_that_cannot_be_asked_has_no_version(): void
    {
        $versions = new WebserverVersion($this->host([]));

        $this->assertNull($versions->nginx());
        $this->assertNull($versions->apache());
        $this->assertNull($versions->litespeed('litespeed'));
    }

    public function test_output_without_a_version_is_no_version(): void
    {
        $versions = new WebserverVersion($this->host([
            'compose.nginxVersion' => "sh: 1: nginx: not found\n",
            'compose.apacheVersion' => "Server version: unknown\n",
            'compose.litespeedVersion' => "\n",
        ]));

        $this->assertNull($versions->nginx());
        $this->assertNull($versions->apache());
        $this->assertNull($versions->litespeed('litespeed'));
    }

    public function test_a_version_read_is_kept_and_the_webserver_is_not_asked_again(): void
    {
        $host = $this->host(['compose.nginxVersion' => self::NGINX]);

        (new WebserverVersion($host))->nginx();
        $host->answers['compose.nginxVersion'] = "nginx version: nginx/1.32.0\n";

        $this->assertSame('1.31.9', (new WebserverVersion($host))->nginx());
        $this->assertSame(['compose.nginxVersion'], $host->asked);
    }

    public function test_a_version_that_could_not_be_read_is_asked_again(): void
    {
        $host = $this->host([]);

        (new WebserverVersion($host))->nginx();
        $host->answers['compose.nginxVersion'] = self::NGINX;

        $this->assertSame('1.31.9', (new WebserverVersion($host))->nginx());
        $this->assertSame(['compose.nginxVersion', 'compose.nginxVersion'], $host->asked);
    }

    public function test_litespeed_and_openlitespeed_are_kept_apart(): void
    {
        $host = $this->host(['compose.litespeedVersion' => "6.3.5\n"]);

        (new WebserverVersion($host))->litespeed('litespeed');
        $host->answers['compose.litespeedVersion'] = "1.9.0\n";

        $this->assertSame('1.9.0', (new WebserverVersion($host))->litespeed('openlitespeed'));
    }

    public function test_each_driver_names_its_version_in_its_details(): void
    {
        $host = $this->host(['compose.nginxVersion' => self::NGINX, 'compose.apacheVersion' => self::HTTPD]);

        $this->assertSame('1.31.9', (new Nginx($host))->getDetails()['version']);
        $this->assertSame('2.4.67', (new Apache($host))->getDetails()['version']);
        $this->assertSame('nginx 1.31.9', (new NginxProxy($host))->getDetails()['version']);
    }

    public function test_nginx_proxy_without_a_readable_nginx_has_no_version(): void
    {
        $this->assertNull((new NginxProxy($this->host([])))->getDetails()['version']);
    }

    /** @param array<string, string> $answers */
    private function host(array $answers): System
    {
        return new class ($answers) extends System {
            /** @var list<?string> */
            public array $asked = [];

            /** @param array<string, string> $answers */
            public function __construct(public array $answers) {}

            public function engineDirPath(): string
            {
                return '/opt/engine';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $action = LocalRoot::action(array_values((array) $cmd));
                $this->asked[] = $action;

                return $this->answers[$action] ?? throw new DockerErrorException('service "sites-http" is not running');
            }

            public function runProcessWithCallbacks(
                string|array $cmd,
                array $env = [],
                int $timeout = 600,
                ?callable $onStart = null,
                ?callable $onOutput = null,
                ?StepWatchdog $watchdog = null
            ): Process {
                throw new \LogicException('No process may start from this test.');
            }
        };
    }
}
