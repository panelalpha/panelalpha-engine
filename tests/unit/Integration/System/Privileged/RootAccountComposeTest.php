<?php

namespace Tests\Integration\System\Privileged;

use App\System\Privileged;
use App\System\Privileged\ComposeStack;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRoot;

final class RootAccountComposeTest extends TestCase
{
    public function test_the_broker_takes_it_as_a_client_it_runs_itself_and_builds_the_client_s_argv(): void
    {
        $stop = Privileged::accountCompose('alice', new ComposeStack('/home/alice/project', [], ['/home/alice/project/docker-compose.yml']))->stop('web');

        $this->assertSame(['pa-root', ...array_slice($stop, 1)], LocalRoot::plain($stop));
        $this->assertSame([
            'argv' => ['docker', 'compose', '--project-directory', '/home/alice/project', '-f', '/home/alice/project/docker-compose.yml', 'stop', '--', 'web'],
            'environment' => [['PWD', '/home/alice/project']],
            'workdir' => '/home/alice/project',
            'root' => false,
        ], LocalRoot::accountClient($stop));
    }

    public function test_the_client_environment_is_the_one_the_brokers_sandbox_starts_the_client_with(): void
    {
        $script = 'import json; from types import SimpleNamespace; from rootbroker import sandbox; '
            .'print(json.dumps(sandbox.environment(SimpleNamespace(home="/home/alice", name="alice"), '
            .'{"PWD": "/home/alice/project", "DOCKER_CONFIG": "/home/alice/.panelalpha-docker"}, "/run/relay")))';
        exec('PYTHONPATH='.escapeshellarg(dirname(LocalRoot::client(), 2)).' python3 -c '.escapeshellarg($script), $output, $status);
        $this->assertSame(0, $status);
        $broker = json_decode(implode("\n", $output), true);

        $environment = Privileged::accountCompose('alice')->clientEnvironment(
            '/home/alice/',
            ['PWD' => '/home/alice/project', 'DOCKER_CONFIG' => '/home/alice/.panelalpha-docker'],
        );

        ksort($broker);
        ksort($environment);
        $this->assertSame($broker, $environment);
    }
}
