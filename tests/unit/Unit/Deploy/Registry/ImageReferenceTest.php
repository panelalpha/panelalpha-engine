<?php

namespace Tests\Unit\Deploy\Registry;

use App\Lib\Deploy\Registry\ImageReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImageReferenceTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function references(): array
    {
        return [
            'official image' => ['nginx', 'docker.io', 'library/nginx', 'latest', 'registry-1.docker.io'],
            'hub user image with tag' => ['n8nio/n8n:1.80.0', 'docker.io', 'n8nio/n8n', '1.80.0', 'registry-1.docker.io'],
            'hub alias' => ['index.docker.io/library/redis:7', 'docker.io', 'library/redis', '7', 'registry-1.docker.io'],
            'ghcr' => ['ghcr.io/nginxinc/nginx-unprivileged:stable-alpine', 'ghcr.io', 'nginxinc/nginx-unprivileged', 'stable-alpine', 'ghcr.io'],
            'quay' => ['quay.io/minio/minio:RELEASE.2025-09-07T16-13-09Z', 'quay.io', 'minio/minio', 'RELEASE.2025-09-07T16-13-09Z', 'quay.io'],
            'gitlab, deep path' => ['registry.gitlab.com/group/sub/app:v1', 'registry.gitlab.com', 'group/sub/app', 'v1', 'registry.gitlab.com'],
            'self-hosted with port' => ['registry.example.com:5000/app', 'registry.example.com:5000', 'app', 'latest', 'registry.example.com:5000'],
            'own domain' => ['docker.n8n.io/n8nio/n8n:2.48.8', 'docker.n8n.io', 'n8nio/n8n', '2.48.8', 'docker.n8n.io'],
        ];
    }

    #[DataProvider('references')]
    public function test_an_image_is_read_as_docker_reads_it(string $image, string $registry, string $repository, string $reference, string $apiHost): void
    {
        $parsed = ImageReference::parse($image);

        $this->assertNotNull($parsed);
        $this->assertSame([$registry, $repository, $reference, $apiHost], [$parsed->registry, $parsed->repository, $parsed->reference(), $parsed->apiHost()]);
    }

    public function test_a_digest_is_asked_for_rather_than_the_tag_beside_it(): void
    {
        $digest = 'sha256:'.str_repeat('a', 64);
        $parsed = ImageReference::parse("ghcr.io/techarohq/anubis:v1.27.0@{$digest}");

        $this->assertSame($digest, $parsed?->reference());
        $this->assertSame('v1.27.0', $parsed?->tag);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalid(): array
    {
        return [
            'empty' => [''],
            'upper-case repository' => ['Nginx'],
            'space' => ['nginx latest'],
            'option' => ['--privileged'],
            'trailing colon' => ['nginx:'],
            'yaml injection' => ["nginx\nprivileged: true"],
            'scheme' => ['https://ghcr.io/a/b'],
            'double slash' => ['ghcr.io//b'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_what_docker_would_not_read_as_an_image_is_refused(string $image): void
    {
        $this->assertNull(ImageReference::parse($image));
    }

    public function test_the_name_is_the_last_path_component(): void
    {
        $this->assertSame('n8n', ImageReference::parse('docker.n8n.io/n8nio/n8n:1')?->name());
        $this->assertSame('nginx', ImageReference::parse('nginx')?->name());
    }
}
