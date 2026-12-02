<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\System\Project\Dind\HostCompile;
use PHPUnit\Framework\TestCase;

/**
 * The golang alpine image has no C compiler, so `go` builds with cgo off and a package that needs it fails:
 * chainlink's go-duckdb and wasmtime-go on `undefined: Conn` / `undefined: Engine`, duckdb-go-bindings on
 * "build constraints exclude all Go files". The failed build names those packages; the compile is then run
 * again in the Debian image of the same minor, which the app is run on.
 */
class GoRuntimeCgoTest extends TestCase
{
    private const FAILURE = <<<'OUT'
    # github.com/marcboeker/go-duckdb
    /var/cache/pa-js/go/mod/github.com/marcboeker/go-duckdb@v1.8.5/transaction.go:6:5: undefined: Conn
    # github.com/bytecodealliance/wasmtime-go/v50
    /var/cache/pa-js/go/mod/github.com/bytecodealliance/wasmtime-go/v50@v50.0.0/module_feats_cranelift_wat.go:9:32: undefined: Engine
    PANELALPHA: Go package needs cgo: github.com/marcboeker/go-duckdb
    PANELALPHA: Go package needs cgo: github.com/bytecodealliance/wasmtime-go/v50
    PANELALPHA: Go package needs cgo: github.com/marcboeker/go-duckdb
    OUT;

    public function test_the_packages_a_failed_build_needed_cgo_for_are_read_from_its_output(): void
    {
        $this->assertSame(
            ['github.com/marcboeker/go-duckdb', 'github.com/bytecodealliance/wasmtime-go/v50'],
            GoRuntime::cgoPackages(self::FAILURE)
        );
        $this->assertSame([], GoRuntime::cgoPackages('main.go:3:2: undefined: GetBuildTime'));
        // Quoted inside another line, as in a `RUN` line Docker echoes back, it is not the build's report.
        $this->assertSame([], GoRuntime::cgoPackages('>>> RUN print "PANELALPHA: Go package needs cgo: " $1'));
    }

    public function test_an_official_alpine_go_image_has_a_debian_image_of_the_same_minor(): void
    {
        $this->assertSame('golang:1.27-bookworm', GoRuntime::cgoImage('golang:1.27-alpine'));
        $this->assertSame('golang:1.22-bookworm', GoRuntime::cgoImage('golang:1.22-alpine3.20'));
        $this->assertSame('golang:1.25.4-bookworm', GoRuntime::cgoImage('docker.io/library/golang:1.25.4-alpine'));
        $this->assertNull(GoRuntime::cgoImage('golang:1.27'));
        $this->assertNull(GoRuntime::cgoImage('registry.example.com/golang:1.27-alpine'));
        $this->assertNull(GoRuntime::cgoImage('panelalpha/go:1.27-alpine'));
    }

    public function test_only_a_go_compile_in_its_own_alpine_image_that_needed_cgo_is_retried(): void
    {
        $decision = ['strategy' => 'go', 'image' => 'golang:1.27-alpine'];

        $this->assertSame('golang:1.27-bookworm', HostCompile::retryCgoImage($decision, 'golang:1.27-alpine', self::FAILURE));
        $this->assertNull(HostCompile::retryCgoImage($decision, 'golang:1.27-alpine', 'cmd/server/main.go:52:15: undefined: GetBuildTime'));
        $this->assertNull(HostCompile::retryCgoImage(['strategy' => 'rust'] + $decision, 'golang:1.27-alpine', self::FAILURE));
        // An operator's own Go image, or a compile that already ran elsewhere, is left alone.
        $this->assertNull(HostCompile::retryCgoImage(['image' => 'acme/go:1.27-alpine'] + $decision, 'acme/go:1.27-alpine', self::FAILURE));
        $this->assertNull(HostCompile::retryCgoImage($decision, 'golang:1.27', self::FAILURE));
    }
}
