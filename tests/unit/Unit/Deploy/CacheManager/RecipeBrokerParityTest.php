<?php

namespace Tests\Unit\Deploy\CacheManager;

use App\Lib\Deploy\CacheManager\NodeBuildImage;
use App\Lib\Deploy\CacheManager\NodeBuildToolsImage;
use App\Lib\Deploy\CacheManager\RecipeFiles;
use App\Lib\Deploy\CacheManager\RustBuildToolsImage;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecipeBrokerCases;

/** Core names and checks an image by the Dockerfile the root broker builds, so both render the same bytes. */
final class RecipeBrokerParityTest extends TestCase
{
    public function test_core_renders_each_broker_case_to_the_dockerfile_the_broker_builds(): void
    {
        $file = (string) file_get_contents(dirname(__DIR__, 5).RecipeBrokerCases::FILE);

        $this->assertSame(json_decode($file, true, flags: JSON_THROW_ON_ERROR), RecipeBrokerCases::all());
    }

    public function test_a_fingerprinted_tag_still_hashes_the_dockerfile_it_was_named_by(): void
    {
        $this->assertSame('panelalpha/build-node:gradle-8-jdk21-pac5cbf98b', NodeBuildImage::tag('gradle:8-jdk21', 'node:22-bookworm-slim'));
        $this->assertSame('panelalpha/build-rust:rust-1-bookworm-pac78c6cee', RustBuildToolsImage::tag('rust:1-bookworm', ['protobuf-compiler', 'libprotobuf-dev']));
        $this->assertSame('panelalpha/build-node-tools:oven-bun-1-pa792ad31c', NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES));
    }

    public function test_the_recipes_are_read_from_the_broker_tree(): void
    {
        $this->assertSame(realpath(dirname(__DIR__, 5).'/dockerfiles/root-broker/recipes'), RecipeFiles::directory());
    }
}
