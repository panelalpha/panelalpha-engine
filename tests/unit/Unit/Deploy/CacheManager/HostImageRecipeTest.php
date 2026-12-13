<?php

namespace Tests\Unit\Deploy\CacheManager;

use App\Lib\Deploy\CacheManager\BuildToolsImage;
use App\Lib\Deploy\CacheManager\BuildToolsRecipe;
use App\Lib\Deploy\CacheManager\HostImageRecipe;
use App\Lib\Deploy\CacheManager\NodeBuildImage;
use App\Lib\Deploy\CacheManager\NodeBuildRecipe;
use App\Lib\Deploy\CacheManager\NodeBuildToolsImage;
use App\Lib\Deploy\CacheManager\PhpBaseRecipe;
use App\Lib\Deploy\CacheManager\RuntimeBaseRecipe;
use App\Lib\Deploy\CacheManager\RustBuildToolsImage;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\System\Privileged\InvalidArgument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A host image's Dockerfile, byte for byte: every host rebuilds the image when it changes. */
final class HostImageRecipeTest extends TestCase
{
    #[DataProvider('recipes')]
    public function test_a_recipe_writes_this_dockerfile(HostImageRecipe $recipe, string $sha256): void
    {
        $this->assertSame($sha256, hash('sha256', $recipe->dockerfile()));
    }

    /** @return iterable<string, array{HostImageRecipe, string}> */
    public static function recipes(): iterable
    {
        yield 'php base 8.3' => [
            new PhpBaseRecipe('php:8.3-apache-bookworm', [], []),
            '74b3f46689b9f52eb0be5103a423ef142d5bec1f4abd10a4a1df07d52f68c166',
        ];
        yield 'php base 8.3 with imap' => [
            new PhpBaseRecipe('php:8.3-apache-bookworm', ['imap'], []),
            '28d1a6759a6fb505dd165bdaa2abf094c94034c7688f13e115e7c7772894c9a5',
        ];
        yield 'php base 8.3 with ffmpeg and mediainfo' => [
            new PhpBaseRecipe('php:8.3-apache-bookworm', [], ['ffmpeg', 'mediainfo']),
            'c9990207581a31ec5f41b033619705435a3c043da0033182c87fcb55f74a3d50',
        ];
        yield 'php base 8.4 with imap and mediainfo' => [
            new PhpBaseRecipe('php:8.4-apache-bookworm', ['imap'], ['mediainfo']),
            '6045ef18e162371b96af4014c0b00260c19e0d0f1b913752602d38e4ae76010e',
        ];
        yield 'php base 8.2 with four extras' => [
            new PhpBaseRecipe('php:8.2-apache-bookworm', ['imap', 'mailparse', 'mongodb', 'zmq'], []),
            '15a93fc9d1ccbcaf4ea631a251894544a6c9de3255ecb20a9a669f5b306a61b6',
        ];
        yield 'ruby base 3.3' => [
            new RuntimeBaseRecipe('ruby', 'ruby:3.3-slim-bookworm', ['build-essential', 'curl', 'git', 'libjemalloc2', 'libpq-dev', 'libyaml-dev']),
            '6c7c99961ce59cb228d0673eeb5cb132c83409b4bba69ddebe13eacbd08d1bb4',
        ];
        yield 'python base 3.12' => [
            new RuntimeBaseRecipe('python', 'python:3.12-slim', ['build-essential', 'curl', 'git', 'libpq-dev', 'pkg-config']),
            '4562324d42218c96ca8f0a4414c1f4fb0e57e77496e9b2a494a163fc899b39f1',
        ];
        yield 'node build in gradle' => [
            new NodeBuildRecipe('gradle:8-jdk21', 'node:22-bookworm-slim'),
            '4e93f2f0304e004bff300b170107716f54789112bc56d6bb08a73fab9bd7e42c',
        ];
        yield 'node build in the php base' => [
            new NodeBuildRecipe('panelalpha/php:8.3-apache-bookworm-pa20261007', 'node:22-bookworm-slim'),
            '08ab629b0362fec49f265e28b8ca6492762ebb2eb3ec37625e6681c0e38c9537',
        ];
        yield 'rust build tools' => [
            new BuildToolsRecipe('rust:1-bookworm', ['libprotobuf-dev', 'protobuf-compiler']),
            '1618f834033e33b3106e21563ad67c2907f5d80d908adfdccbe8c07858794263',
        ];
        yield 'rust build tools through clippy' => [
            new BuildToolsRecipe('rust:1-bookworm', [], ['clippy']),
            '036358dcee4bd9e36fa853289e26654d5e549379df8ddbb30806f9d04dbd2ad1',
        ];
        yield 'rust build tools and clippy' => [
            new BuildToolsRecipe('rust:1-bookworm', ['cmake'], ['clippy']),
            'c4a0456943e33b5e2a51aa571ba89339779dd5b76653fca12db2a9b0818878fd',
        ];
        yield 'bun build tools' => [
            new BuildToolsRecipe('oven/bun:1', ['g++', 'make', 'python3']),
            'f5670bf942b9b2e204769b85137467add4dbc43b8dc0b50508c3da16f25bdd16',
        ];
    }

    public function test_a_fingerprinted_tag_hashes_the_dockerfile(): void
    {
        $this->assertSame('panelalpha/build-node:gradle-8-jdk21-pac5cbf98b', NodeBuildImage::tag('gradle:8-jdk21', 'node:22-bookworm-slim'));
        $this->assertSame('panelalpha/build-rust:rust-1-bookworm-pac78c6cee', RustBuildToolsImage::tag('rust:1-bookworm', ['protobuf-compiler', 'libprotobuf-dev']));
        $this->assertSame('panelalpha/build-node-tools:oven-bun-1-pa792ad31c', NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES));
    }

    public function test_a_build_image_that_would_write_its_own_instruction_has_no_recipe(): void
    {
        $this->assertNull(NodeBuildImage::recipe('gradle:8', "node:22\nRUN id"));
        $this->assertNull(NodeBuildImage::recipe('--platform=x', 'node:22'));
        $this->assertNull(BuildToolsImage::recipe("rust:1\nRUN id", ['cmake']));
    }

    #[DataProvider('refused')]
    public function test_a_value_that_would_write_its_own_instruction_is_refused(HostImageRecipe $recipe): void
    {
        $this->expectException(InvalidArgument::class);

        $recipe->dockerfile();
    }

    /** @return iterable<string, array{HostImageRecipe}> */
    public static function refused(): iterable
    {
        yield 'php image that is an option' => [new PhpBaseRecipe('--pull', [], [])];
        yield 'php image with a second instruction' => [new PhpBaseRecipe("php:8.3\nRUN id", [], [])];
        yield 'php extension with a newline' => [new PhpBaseRecipe('php:8.3', ["imap\nRUN id"], [])];
        yield 'php extension with a trailing newline' => [new PhpBaseRecipe('php:8.3', ["imap\n"], [])];
        yield 'php package with a second command' => [new PhpBaseRecipe('php:8.3', [], ['ffmpeg;id'])];
        yield 'ruby package that is an option' => [new RuntimeBaseRecipe('ruby', 'ruby:3.3', ['--allow-downgrades'])];
        yield 'python image climbing out' => [new RuntimeBaseRecipe('python', '../python:3', ['gcc'])];
        yield 'build tools package with a space' => [new BuildToolsRecipe('rust:1', ['a b'])];
        yield 'rustup component that is an option' => [new BuildToolsRecipe('rust:1', [], ['--toolchain'])];
    }
}
