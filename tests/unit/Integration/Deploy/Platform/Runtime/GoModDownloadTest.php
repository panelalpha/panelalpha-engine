<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\PlatformRegistry;
use App\Lib\Deploy\Platform\PlatformValues;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use PHPUnit\Framework\TestCase;

/**
 * `go mod download` ignores vendor/ and fetches every module of the graph, a private one too. github.com/nhost/nhost
 * vendors github.com/nhost/be, which no proxy serves, while `go build` reads vendor/ and needs nothing.
 */
class GoModDownloadTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-go-download-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/vendor', 0o755, true);
        file_put_contents($this->dir.'/main.go', "package main\n\nfunc main() {}\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function module(string $go, ?string $modules): ProjectContext
    {
        file_put_contents($this->dir.'/go.mod', "module github.com/nhost/nhost\n\n{$go}\n\nrequire github.com/nhost/be v0.0.0-20261029102846-fa942b9f3f1e\n");
        if ($modules !== null) {
            file_put_contents($this->dir.'/vendor/modules.txt', $modules);
        }

        return ProjectContext::at($this->dir);
    }

    public function test_a_module_that_builds_from_vendor_downloads_nothing(): void
    {
        $modules = "# github.com/nhost/be v0.0.0-20261029102846-fa942b9f3f1e\n## explicit; go 1.27.0\ngithub.com/nhost/be/lib/graphql\n";

        $this->assertSame('', GoRuntime::downloadCommand($this->module('go 1.27.0', $modules)));
    }

    public function test_a_module_without_a_vendor_tree_downloads_its_graph(): void
    {
        $this->assertSame('go mod download', GoRuntime::downloadCommand($this->module('go 1.27.0', null)));
        $this->assertSame('go mod download', GoRuntime::downloadCommand($this->module('go 1.27.0', "\n")));
    }

    /** Before go 1.14 cmd/go builds from the module cache even with vendor/ present. */
    public function test_a_vendor_tree_older_go_does_not_build_from_keeps_the_download(): void
    {
        $this->assertSame('go mod download', GoRuntime::downloadCommand($this->module('go 1.13', "# example.com/a v1.0.0\n")));
        $this->assertSame('go mod download', GoRuntime::downloadCommand($this->module('', "# example.com/a v1.0.0\n")));
    }

    public function test_the_shipped_go_platform_leaves_the_download_out_of_a_vendored_build(): void
    {
        $manifest = PlatformRegistry::find('go');
        $this->assertNotNull($manifest);

        $vendored = PlatformValues::resolvedCommands($manifest, $this->module('go 1.27.0', "# github.com/nhost/be v0.0.0-20261029102846-fa942b9f3f1e\n"));
        $this->assertSame('', $vendored['go-mod-download']);

        unlink($this->dir.'/vendor/modules.txt');
        $plain = PlatformValues::resolvedCommands($manifest, ProjectContext::at($this->dir));
        $this->assertSame('go mod download', $plain['go-mod-download']);
    }
}
