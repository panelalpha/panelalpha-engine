<?php

namespace Tests\Unit\System;

use App\System\PanelEditionImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PanelEditionImageTest extends TestCase
{
    /** @return array<string, array{string, ?string, ?string}> */
    public static function references(): array
    {
        $digest = '@sha256:' . str_repeat('a', 64);

        return [
            'pro' => ['ghcr.io/panelalpha/single-server-pro:v2.1.0', 'single-server-pro', 'v2.1.0'],
            'community develop build' => ['ghcr.io/panelalpha/single-server-community:develop', 'single-server-community', 'develop'],
            'the Community release name' => ['ghcr.io/panelalpha/panel:v2.1.0', 'single-server-community', 'v2.1.0'],
            'multi server' => ['ghcr.io/panelalpha/multi-server-business:v2.1.0', 'multi-server-business', 'v2.1.0'],
            'no tag' => ['ghcr.io/panelalpha/single-server-pro', 'single-server-pro', null],
            'by digest' => ['ghcr.io/panelalpha/single-server-pro' . $digest, 'single-server-pro', null],
            'tag and digest' => ['ghcr.io/panelalpha/single-server-pro:v2.1.0' . $digest, 'single-server-pro', null],
            'another registry' => ['registry.example.test:5000/panelalpha/single-server-pro:e2e', null, 'e2e'],
            'another repository' => ['ghcr.io/acme/single-server-pro:v1', null, 'v1'],
            'a nested name' => ['ghcr.io/panelalpha/x/single-server-pro:v1', null, 'v1'],
            'a port and no tag' => ['registry.example.test:5000/panel', null, null],
        ];
    }

    #[DataProvider('references')]
    public function test_the_edition_and_tag_a_reference_names(string $reference, ?string $edition, ?string $tag): void
    {
        $this->assertSame($edition, PanelEditionImage::edition($reference));
        $this->assertSame($tag, PanelEditionImage::tag($reference));
    }

    public function test_a_switch_target_is_always_the_published_image(): void
    {
        $this->assertSame('ghcr.io/panelalpha/single-server-business:v2.1.0', PanelEditionImage::reference('single-server-business', 'v2.1.0'));
        $this->assertNotContains(PanelEditionImage::MULTI_SERVER, PanelEditionImage::SWITCHABLE);
    }
}
