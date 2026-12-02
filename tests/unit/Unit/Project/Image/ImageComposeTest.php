<?php

namespace Tests\Unit\Project\Image;

use App\Lib\Project\Image\ImageCompose;
use App\Lib\Project\Image\ImageSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class ImageComposeTest extends TestCase
{
    public function test_the_image_runs_as_one_service_with_its_port_volumes_and_env_file(): void
    {
        $compose = Yaml::parse(ImageCompose::render(ImageSource::fromArray([
            'image' => 'docker.n8n.io/n8nio/n8n:2.48.8',
            'port' => 5678,
            'volumes' => ['data' => '/home/node/.n8n'],
        ])));

        $this->assertSame([
            'services' => [
                'app' => [
                    'image' => 'docker.n8n.io/n8nio/n8n:2.48.8',
                    'restart' => 'unless-stopped',
                    'env_file' => [['path' => '.env', 'required' => false]],
                    'ports' => ['5678:5678'],
                    'volumes' => ['data:/home/node/.n8n'],
                ],
            ],
            'volumes' => ['data' => []],
        ], $compose);
    }

    public function test_a_command_is_kept_as_sent_and_a_worker_publishes_no_port(): void
    {
        $compose = ImageCompose::compose(ImageSource::fromArray(['image' => 'acme/bot:1', 'command' => ['run', '--queue', 'mail']]));

        $this->assertSame(['run', '--queue', 'mail'], $compose['services']['app']['command']);
        $this->assertArrayNotHasKey('ports', $compose['services']['app']);
        $this->assertArrayNotHasKey('volumes', $compose);
    }

    public function test_a_named_volume_is_declared_as_an_empty_map_not_a_list(): void
    {
        $yaml = ImageCompose::render(ImageSource::fromArray(['image' => 'nginx', 'port' => 80, 'volumes' => ['html' => '/usr/share/nginx/html']]));

        $this->assertStringContainsString("volumes:\n  html: {}", $yaml);
    }
}
