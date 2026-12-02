<?php

namespace Tests\Integration\Project\Image;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\Registry\ImageLookup;
use App\Lib\Project\Image\ImageSource;
use App\Lib\Project\Image\ImageSourceProbe;
use Tests\TestCase;

/** What the registry's answer means before anything is created. */
class ImageSourceProbeTest extends TestCase
{
    public function test_a_found_image_fills_in_its_port_and_volumes(): void
    {
        $source = ImageSourceProbe::completed($this->source('n8nio/n8n:1'), ImageLookup::found([5678], ['/home/node/.n8n']), false, false);

        $this->assertSame(5678, $source->port);
        $this->assertSame(['home-node-n8n' => '/home/node/.n8n'], $source->volumes);
    }

    public function test_a_private_image_asked_anonymously_says_to_send_a_login(): void
    {
        $problem = $this->refusal($this->source('ghcr.io/acme/app:1'), ImageLookup::failed(ImageLookup::DENIED), false);

        $this->assertSame(['source.image', 'source_image_denied'], [$problem['field'], $problem['code']]);
        $this->assertStringContainsString('source.auth', $problem['message']);
    }

    public function test_a_refused_login_is_named_as_the_login(): void
    {
        $problem = $this->refusal($this->source('ghcr.io/acme/app:1'), ImageLookup::failed(ImageLookup::DENIED), true);

        $this->assertStringContainsString('refused the login', $problem['message']);
    }

    public function test_a_missing_tag_and_a_foreign_platform_are_refused(): void
    {
        $this->assertSame('source_image_not_found', $this->refusal($this->source('nginx:nope'), ImageLookup::failed(ImageLookup::NOT_FOUND))['code']);
        $this->assertSame('source_image_no_platform', $this->refusal($this->source('acme/arm:1'), ImageLookup::failed(ImageLookup::NO_PLATFORM, 'linux/amd64'))['code']);
    }

    public function test_an_image_exposing_several_ports_needs_one_named(): void
    {
        $problem = $this->refusal($this->source('minio/minio'), ImageLookup::found([9000, 9001], []));

        $this->assertSame(['source.port', 'source_port_required'], [$problem['field'], $problem['code']]);
        $this->assertStringContainsString('9000, 9001', $problem['message']);
    }

    public function test_a_registry_that_could_not_be_asked_refuses_nothing_once_the_port_is_given(): void
    {
        $source = ImageSourceProbe::completed($this->source('registry.lan:5000/app:1', 8080), ImageLookup::failed(ImageLookup::UNKNOWN, 'timeout'), false, false);

        $this->assertSame(8080, $source->port);
        $this->assertSame('source_port_required', $this->refusal($this->source('registry.lan:5000/app:1'), ImageLookup::failed(ImageLookup::UNKNOWN))['code']);
    }

    public function test_a_worker_needs_no_port(): void
    {
        $this->assertNull(ImageSourceProbe::completed($this->source('acme/bot:1'), ImageLookup::found([], []), true, false)->port);
    }

    private function source(string $image, ?int $port = null): ImageSource
    {
        return ImageSource::fromArray(array_filter(['image' => $image, 'port' => $port]));
    }

    /** @return array<string, mixed> */
    private function refusal(ImageSource $source, ImageLookup $lookup, bool $loggedIn = false): array
    {
        try {
            ImageSourceProbe::completed($source, $lookup, false, $loggedIn);
        } catch (ProblemException $e) {
            return $e->problems[0];
        }
        $this->fail('The probe refused nothing.');
    }
}
