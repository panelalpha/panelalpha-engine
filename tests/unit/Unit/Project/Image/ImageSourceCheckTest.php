<?php

namespace Tests\Unit\Project\Image;

use App\Lib\Project\Image\ImageSourceCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImageSourceCheckTest extends TestCase
{
    public function test_a_complete_source_has_no_problems(): void
    {
        $this->assertSame([], ImageSourceCheck::problems([
            'image' => 'ghcr.io/acme/app:1.4.0',
            'port' => 3000,
            'volumes' => ['data' => '/srv/data'],
            'command' => 'node server.js',
            'auth' => ['type' => 'token', 'username' => 'bot', 'token' => 'vault:abc'],
        ]));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'no image' => [[], 'source.image', 'source_image_required'],
            'not an image' => [['image' => 'Not An Image'], 'source.image', 'source_image_invalid'],
            'port out of range' => [['image' => 'nginx', 'port' => 70000], 'source.port', 'source_port_invalid'],
            'port as text' => [['image' => 'nginx', 'port' => '80'], 'source.port', 'source_port_invalid'],
            'volumes as a list' => [['image' => 'nginx', 'volumes' => ['/data']], 'source.volumes', 'source_volumes_must_be_object'],
            'relative volume path' => [['image' => 'nginx', 'volumes' => ['data' => 'data']], 'source.volumes.data', 'source_volume_path_invalid'],
            'volume path escaping' => [['image' => 'nginx', 'volumes' => ['data' => '/srv/../etc']], 'source.volumes.data', 'source_volume_path_invalid'],
            'volume path with a mode' => [['image' => 'nginx', 'volumes' => ['data' => '/srv:ro']], 'source.volumes.data', 'source_volume_path_invalid'],
            'volume name' => [['image' => 'nginx', 'volumes' => ['Bad Name' => '/srv']], 'source.volumes.Bad Name', 'source_volume_name_invalid'],
            'one path twice' => [['image' => 'nginx', 'volumes' => ['a' => '/srv', 'b' => '/srv']], 'source.volumes', 'source_volumes_path_repeated'],
            'empty command' => [['image' => 'nginx', 'command' => []], 'source.command', 'source_command_invalid'],
            'command of numbers' => [['image' => 'nginx', 'command' => ['run', 1]], 'source.command', 'source_command_invalid'],
            'deploy key auth' => [['image' => 'nginx', 'auth' => ['type' => 'deploy_key']], 'source.auth.type', 'source_auth_type_invalid'],
            'token without user' => [['image' => 'nginx', 'auth' => ['type' => 'token', 'token' => 't']], 'source.auth.username', 'source_auth_username_required'],
            'user without token' => [['image' => 'nginx', 'auth' => ['type' => 'token', 'username' => 'u']], 'source.auth.token', 'source_auth_token_required'],
            'git key in auth' => [['image' => 'nginx', 'auth' => ['type' => 'token', 'username' => 'u', 'token' => 't', 'key' => 'k']], 'source.auth.key', 'unknown_field'],
        ];
    }

    /** @param array<string, mixed> $source */
    #[DataProvider('refusals')]
    public function test_a_malformed_source_is_refused_naming_the_field(array $source, string $field, string $code): void
    {
        $problems = ImageSourceCheck::problems($source);

        $this->assertContains([$field, $code], array_map(fn (array $p): array => [$p['field'], $p['code']], $problems));
    }
}
