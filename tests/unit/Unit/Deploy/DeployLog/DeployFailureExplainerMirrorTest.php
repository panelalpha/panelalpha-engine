<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;

class DeployFailureExplainerMirrorTest extends TestCase
{
    private const DOCKER_HUB_MIRROR_500 = <<<'OUT'
#2 [internal] load metadata for docker.io/library/node:24-alpine
#2 ERROR: unexpected status from HEAD request to http://panelalpha-registry-proxy:5000/v2/library/node/manifests/24-alpine?ns=docker.io: 500 Internal Server Error
------
 > [internal] load metadata for docker.io/library/node:24-alpine:
------
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
failed to solve: node:24-alpine: failed to resolve source metadata for docker.io/library/node:24-alpine: unexpected status from HEAD request to http://panelalpha-registry-proxy:5000/v2/library/node/manifests/24-alpine?ns=docker.io: 500 Internal Server Error
OUT;

    public function test_a_docker_hub_mirror_server_error_names_the_mirror_not_a_missing_image(): void
    {
        $match = DeployFailureExplainer::match(self::DOCKER_HUB_MIRROR_500);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringStartsWith(
            'The base image node:24-alpine could not be downloaded: this server\'s registry mirror panelalpha-registry-proxy '
                .'answered "500 Internal Server Error". This is a fault on the server, not in the project',
            $match['message']
        );
        $this->assertStringContainsString('a Docker Hub login', $match['message']);
        $this->assertStringNotContainsString('may not exist', $match['message']);
    }

    public function test_the_failure_region_of_the_log_is_explained_the_same(): void
    {
        $region = FailureOutput::select(self::DOCKER_HUB_MIRROR_500);

        $this->assertSame(
            DeployFailureExplainer::match(self::DOCKER_HUB_MIRROR_500),
            DeployFailureExplainer::match($region)
        );
    }

    public function test_a_ghcr_mirror_server_error_does_not_offer_the_docker_hub_login(): void
    {
        $output = 'failed to solve: ghcr.io/acme/app:1: failed to resolve source metadata for ghcr.io/acme/app:1: unexpected status '
            .'from GET request to http://panelalpha-ghcr-proxy:5000/v2/acme/app/manifests/1: 503 Service Unavailable';

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringStartsWith(
            'The base image ghcr.io/acme/app:1 could not be downloaded: this server\'s registry mirror panelalpha-ghcr-proxy '
                .'answered "503 Service Unavailable".',
            $message
        );
        $this->assertStringNotContainsString('Docker Hub login', $message);
    }

    /**
     * yaojingang/GEORank pins MinIO by digest. Docker Hub no longer has minio/minio, and the mirror answers 500 for a digest
     * Docker Hub does not have (404 only for a missing tag), so the rate limit is named second, after the withdrawn image.
     */
    public function test_a_docker_hub_mirror_500_for_a_digest_names_a_withdrawn_image_not_only_a_rate_limit(): void
    {
        $output = <<<'OUT'
Starting application (docker compose up -d)
Image minio/minio:RELEASE.2025-04-22T22-12-26Z@sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e Pulling
Image minio/minio:RELEASE.2025-04-22T22-12-26Z@sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e Error unknown: failed to resolve reference "docker.io/minio/minio@sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e": unexpected status from HEAD request to http://panelalpha-registry-proxy:5000/v2/minio/minio/manifests/sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e?ns=docker.io: 500 Internal Server Error
Error response from daemon: unknown: failed to resolve reference "docker.io/minio/minio@sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e": unexpected status from HEAD request to http://panelalpha-registry-proxy:5000/v2/minio/minio/manifests/sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e?ns=docker.io: 500 Internal Server Error
.git/info/exclude
pnpm-lock.yaml
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertSame(
            'The base image minio/minio@sha256:a1ea29fa28355559ef137d71fc570e508a214ec84ff8083e39bc5428980b015e could not be '
                .'downloaded: this server\'s registry mirror panelalpha-registry-proxy answered "500 Internal Server Error", and '
                .'fetching it from Docker Hub directly failed as well. The mirror answers 500 not only for a fault of its own '
                .'but also for an image pinned by digest that Docker Hub no longer has. If the image\'s repository page on '
                .'Docker Hub is gone, the publisher has withdrawn it: no tag or digest of it can be pulled, deploying again '
                .'will not help, and the service needs an equivalent image. If the page is still there, Docker Hub most often '
                .'refused on its rate limit for anonymous downloads: deploy again later; if it repeats, the server administrator '
                .'can raise the limit by giving the mirror a Docker Hub login, and should read `docker logs panelalpha-registry-proxy`.',
            $match['message'] ?? null
        );
    }

    public function test_a_server_error_from_a_registry_that_is_not_ours_keeps_the_general_sentence(): void
    {
        $output = 'failed to solve: failed to resolve source metadata for registry.example.com/app:1: unexpected status '
            .'from HEAD request to https://registry.example.com/v2/app/manifests/1: 500 Internal Server Error';

        $this->assertStringContainsString('it may not exist, may be private', (string) DeployFailureExplainer::explain($output));
    }
}
