<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\RustRuntime;
use App\Lib\Deploy\Platform\Runtime\RuntimeImageCatalog;
use App\System\Project\Dind;
use App\System\Project\Dind\HostCompile;
use PHPUnit\Framework\TestCase;
use Tests\Support\RustBuildImageFixtures;

/**
 * A Rust host compile does not run in the image the app runs in. `rust:1-slim-bookworm` ships the toolchain and nothing
 * a build script can link against:
 *
 *     rust:1-bookworm       g++ present   pkg-config present
 *                           /usr/include/openssl/ssl.h present   libssl.so present
 *     rust:1-slim-bookworm  g++ MISSING   pkg-config MISSING
 *                           no openssl headers                  no libssl.so
 *
 * A host compile runs as the account and cannot apt-get `RustRuntime::systemPackages()`, so crates such as
 * `openssl-sys` and `rust-librocksdb-sys` fail. When an operator points the runtime elsewhere in the catalogue, the
 * compile follows.
 */
class RustBuildImageTest extends TestCase
{
    use RustBuildImageFixtures;

    /**
     * The whole point: the compile image is not the runtime image.
     *
     * If these two ever collapse back into one, the slim tag is what the
     * compile gets again and the crates above fail again.
     */
    public function test_the_compile_image_is_not_the_slim_runtime_image(): void
    {
        RuntimeImageCatalog::useConfig(null);

        $this->assertSame('rust:1-slim-bookworm', RustRuntime::imageTag(RustRuntime::VERSION));
        $this->assertSame('rust:1-bookworm', RustRuntime::buildImageTag(RustRuntime::VERSION));
        $this->assertNotSame(
            RustRuntime::imageTag(RustRuntime::VERSION),
            RustRuntime::buildImageTag(RustRuntime::VERSION),
            'a Rust host compile must not run in the slim runtime image'
        );
    }

    /**
     * The host compile runs cargo in `buildImageTag()`, not slim, where the
     * first crate wanting g++, make, or pkg-config and OpenSSL fails.
     */
    public function test_the_host_compile_runs_cargo_in_the_build_image(): void
    {
        RuntimeImageCatalog::useConfig(null);

        $compile = new HostCompile($this->createStub(Dind::class));
        $image = (new \ReflectionMethod($compile, 'commandRuntimeImage'))->invoke(
            $compile,
            ['strategy' => 'rust', 'image' => 'rust:1-slim-bookworm'],
            '/nonexistent'
        );

        $this->assertSame('rust:1-bookworm', $image);
    }

    public function test_only_the_runtime_tag_is_swapped_for_the_build_tag(): void
    {
        RuntimeImageCatalog::useConfig(null);

        $this->assertSame('rust:1-bookworm', RustRuntime::compileImage('rust:1-slim-bookworm'));
        $this->assertSame('rust:1-bookworm', RustRuntime::compileImage(''));
        // A manifest that pinned its own image chose what to compile in.
        $this->assertSame('ghcr.io/acme/rust-musl:1', RustRuntime::compileImage('ghcr.io/acme/rust-musl:1'));
    }
}
