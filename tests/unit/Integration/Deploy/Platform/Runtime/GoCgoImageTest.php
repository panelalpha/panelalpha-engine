<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\PlatformValues;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use Tests\TestCase;

/**
 * A Go module graph that compiles C gets the Debian image, and the build turns cgo on.
 *
 * The Go recipe compiles on `golang:<minor>-alpine`, which carries no C compiler, so Go turns cgo off and every
 * cgo-only package a dependency holds is excluded by build constraints: `github.com/DataDog/zstd: build
 * constraints exclude all Go files in …` on estuary/flow and ongrid. Enabling cgo alone is not enough either —
 * the binary links against the libc it was built with, so the container that runs it has to move with the build
 * image, which is why the swap happens on the decision (the compose file is written before the compile).
 *
 * The other half is that this costs nothing to the projects that do not need it: the Debian image is several
 * hundred MB larger, and the majority of Go projects are pure Go and build and run on alpine exactly as before.
 */
class GoCgoImageTest extends TestCase
{
    private const MAIN = "package main\n\nfunc main() {\n\tprintln(\"up\")\n}\n";

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-go-cgo-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function write(string $relative, string $contents = self::MAIN): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $contents);
    }

    private function context(): ProjectContext
    {
        return ProjectContext::at($this->dir);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function manifest(array $raw): PlatformManifest
    {
        return PlatformManifest::fromArray($raw + [
            'id' => 'go',
            'label' => 'Go',
            'priority' => 760,
            'runtime' => 'command',
            'requires' => ['go' => 'runtime'],
            'detect' => ['file' => 'go.mod'],
        ], 'go.yaml');
    }

    // ---------------------------------------------------------------- the swap

    public function test_a_module_graph_naming_a_cgo_only_dependency_gets_the_debian_image(): void
    {
        $this->write('go.mod', "module github.com/estuary/flow\n\ngo 1.26.0\n");
        $this->write('go.sum', "github.com/!data!dog/zstd v1.5.7 h1:ybO8RBeh29qrxIhCA9E8gKY6xfONU9T6G6aP9DTKfLE=\n");

        // go.sum spells capitals as `!d`, so the entry is `github.com/!data!dog/zstd`.
        $this->assertTrue(GoRuntime::needsCgo($this->context()));
        $this->assertSame('golang:1.26-bookworm', GoRuntime::withCgo('golang:1.26-alpine', $this->context()));
    }

    public function test_the_module_itself_importing_c_is_enough(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('bridge.go', "package main\n\n/*\n#include <stdlib.h>\n*/\nimport \"C\"\n\nfunc main() {}\n");

        $this->assertTrue(GoRuntime::needsCgo($this->context()));
        $this->assertSame('golang:1.22-bookworm', GoRuntime::withCgo('golang:1.22-alpine', $this->context()));
    }

    /**
     * alibaba/loongcollector: the C sits in a nested package of the module itself, behind a `//go:build linux`
     * line, with a pure-Go `!linux` sibling. The `linux` file is the one a Linux build compiles, so it counts.
     */
    public function test_c_in_a_nested_own_package_behind_an_os_constraint_is_found(): void
    {
        $this->write('go.mod', "module github.com/alibaba/ilogtail\n\ngo 1.25.9\n");
        $this->write('plugin_main/plugin_main.go');
        $this->write('plugin_main/wrapmemcpy/wrap_memcpy.go', "//go:build linux\n// +build linux\n\npackage wrapmemcpy\n\n// #include \"wrap_memcpy.h\"\nimport \"C\"\n");
        $this->write('plugin_main/wrapmemcpy/wrap_memcpy_others.go', "//go:build !linux\n// +build !linux\n\npackage wrapmemcpy\n");

        $this->assertTrue(GoRuntime::needsCgo($this->context()));
        $this->assertSame('golang:1.25-bookworm', GoRuntime::withCgo('golang:1.25-alpine', $this->context()));
    }

    public function test_a_file_gated_on_cgo_counts_and_its_pure_go_fallback_does_not(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.24\n");
        $this->write('native.go', "//go:build cgo\n\npackage main\n\nfunc main() {}\n");

        $this->assertTrue(GoRuntime::needsCgo($this->context()));

        // The same tree with the fallback only: `!cgo` is the build that works without a compiler.
        unlink($this->dir.'/native.go');
        $this->write('native.go', "//go:build !cgo\n\npackage main\n\nfunc main() {}\n");
        $this->assertFalse(GoRuntime::needsCgo($this->context()));
    }

    public function test_a_vendor_tree_names_the_same_modules(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.23\n");
        $this->write('vendor/modules.txt', "# github.com/mattn/go-sqlite3 v1.14.24\n## explicit\ngithub.com/mattn/go-sqlite3\n");

        $this->assertTrue(GoRuntime::needsCgo($this->context()));
    }

    public function test_a_pure_go_project_keeps_the_alpine_image(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('go.sum', "github.com/gin-gonic/gin v1.10.0 h1:abc=\n");

        $this->assertFalse(GoRuntime::needsCgo($this->context()));
        $this->assertSame('golang:1.22-alpine', GoRuntime::withCgo('golang:1.22-alpine', $this->context()));
    }

    public function test_a_tag_that_is_not_a_plain_golang_one_is_kept(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('go.sum', "github.com/!data!dog/zstd v1.5.7 h1:abc=\n");

        // A recipe's own image knows its own libc; rewriting it would be a guess.
        $this->assertSame('ghcr.io/acme/go:1', GoRuntime::withCgo('ghcr.io/acme/go:1', $this->context()));
        $this->assertSame('golang:1.22-bookworm', GoRuntime::withCgo('golang:1.22', $this->context()));
    }

    // ------------------------------------------------------------ the command

    public function test_the_build_turns_cgo_on_only_when_the_graph_needs_it(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->assertStringNotContainsString('CGO_ENABLED=1 go build', GoRuntime::buildCommand($this->dir));

        $this->write('go.sum', "github.com/!data!dog/zstd v1.5.7 h1:abc=\n");
        $this->assertStringContainsString('&& CGO_ENABLED=1 go build -o app .', GoRuntime::buildCommand($this->dir));
    }

    /**
     * A cgo-only package the list does not know (wasmtime-go, go-ethereum's secp256k1) still fails with cgo off; that
     * build names it, so the compile runs again on the Debian image. A build with cgo on has nothing to name.
     */
    public function test_a_build_without_cgo_names_the_packages_it_needed_cgo_for_when_it_fails(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $command = GoRuntime::buildCommand($this->dir);

        $this->assertStringContainsString('{ go build -o app . || { [ "$(go env CGO_ENABLED)" != 0 ] || CGO_ENABLED=1 go list -e -deps', $command);
        $this->assertStringContainsString(GoRuntime::CGO_MARKER, $command);
        // A deploy template reads `{{word}}` as a variable.
        $this->assertDoesNotMatchRegularExpression('/\{\{\s*[A-Za-z0-9_]+\s*\}\}/', $command);

        $this->write('go.sum', "github.com/!data!dog/zstd v1.5.7 h1:abc=\n");
        $this->assertStringNotContainsString(GoRuntime::CGO_MARKER, GoRuntime::buildCommand($this->dir));
    }

    // ----------------------------------------------------------- the decision

    public function test_the_decision_carries_the_debian_image_into_the_compose_file(): void
    {
        // The compose file is written before the host compile, so the run image has to be right here, not later.
        $this->write('go.mod', "module example.com/app\n\ngo 1.25\n");
        $this->write('go.sum', "github.com/!data!dog/zstd v1.5.7 h1:abc=\n");

        $decision = PlatformValues::apply($this->manifest([]), $this->context(), []);

        $this->assertSame('golang:1.25-bookworm', $decision['image']);
        $this->assertContains(
            'cgo: a dependency compiles C, so the build and run image is golang:1.25-bookworm (gcc and glibc)',
            $decision['toolchain']
        );
    }

    public function test_a_pure_go_decision_keeps_the_recipe_image(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.25\n");

        $decision = PlatformValues::apply($this->manifest([]), $this->context(), []);

        $this->assertSame('golang:1.25-alpine', $decision['image']);
        $this->assertNotContains('cgo: a dependency compiles C, so the build and run image is golang:1.25-bookworm (gcc and glibc)', $decision['toolchain']);
    }
}
