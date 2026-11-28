<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeYaml;
use PHPUnit\Framework\TestCase;

/** An anchor alone on its line with no key above it anchors the whole document, as Docker reads it. */
class ComposeYamlLeadingAnchorTest extends TestCase
{
    public function test_an_anchor_on_the_first_line_anchors_the_document(): void
    {
        $parsed = ComposeYaml::parse("&base\nservices:\n  app:\n    image: acme/app\n");

        $this->assertSame(['services' => ['app' => ['image' => 'acme/app']]], $parsed);
    }

    public function test_an_anchor_below_only_comments_anchors_the_document(): void
    {
        $parsed = ComposeYaml::parse("# shared settings\n\n&base\nservices:\n  app:\n    image: acme/app\n");

        $this->assertSame(['services' => ['app' => ['image' => 'acme/app']]], $parsed);
    }
}
