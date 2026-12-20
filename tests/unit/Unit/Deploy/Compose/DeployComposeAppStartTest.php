<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\DeployCompose;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class DeployComposeAppStartTest extends TestCase
{
    public function test_the_app_service_runs_the_start_the_repositorys_compose_gives_its_image(): void
    {
        $app = $this->app(['app_start' => ['entrypoint' => ['python'], 'command' => ['-m', 'serpscrap.api_server']]]);

        $this->assertSame(['python'], $app['entrypoint']);
        $this->assertSame(['-m', 'serpscrap.api_server'], $app['command']);
    }

    public function test_a_command_alone_leaves_the_images_entrypoint(): void
    {
        $app = $this->app(['app_start' => ['command' => 'serve --addr :8080']]);

        $this->assertArrayNotHasKey('entrypoint', $app);
        $this->assertSame('serve --addr :8080', $app['command']);
    }

    public function test_without_a_start_the_image_runs_its_own(): void
    {
        $app = $this->app(['app_start' => []]);

        $this->assertArrayNotHasKey('entrypoint', $app);
        $this->assertArrayNotHasKey('command', $app);
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function app(array $decision): array
    {
        return Yaml::parse(DeployCompose::dockerfile('docker/Dockerfile', 8000, $decision))['services']['app'];
    }
}
