<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\RustRuntime;
use App\Lib\Deploy\Platform\Runtime\RustWorkspaceBinary;
use PHPUnit\Framework\TestCase;

/**
 * A virtual Cargo workspace builds one binary per member and none named `app`: the start command used to list
 * them and restart-loop (relay-panel, rust-srec, pley, phase). The member that links a web framework serves.
 */
class RustWorkspaceBinaryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/rust-ws-'.bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmpDir));
    }

    private function write(string $path, string $contents): void
    {
        $file = $this->tmpDir.'/'.$path;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $contents);
    }

    /** A member crate at $dir with a src/main.rs and the given dependency lines. */
    private function member(string $dir, string $name, string $dependencies = '', string $extra = ''): void
    {
        $this->write($dir.'/Cargo.toml', "[package]\nname = \"{$name}\"\nversion = \"0.1.0\"\n{$extra}\n[dependencies]\n{$dependencies}\n");
        $this->write($dir.'/src/main.rs', "fn main() {}\n");
    }

    public function test_the_only_member_on_a_web_framework_serves(): void
    {
        // relay-panel: crates/panel (axum) builds `relay-panel`, crates/node builds the agent.
        $this->write('Cargo.toml', "[workspace]\nresolver = \"2\"\nmembers = [\"crates/*\"]\n");
        $this->member('crates/panel', 'relay-panel', "axum = { workspace = true }\ntokio = \"1\"");
        $this->member('crates/node', 'relay-node', "tokio = \"1\"\nreqwest = \"0.12\"");

        $this->assertSame('relay-panel', RustWorkspaceBinary::serving($this->tmpDir));
        $this->assertSame('target/release/relay-panel', RustRuntime::binaryPath($this->tmpDir));
    }

    public function test_a_member_with_several_binaries_serves_the_one_named_after_it(): void
    {
        // rust-srec: the `rust-srec` member also builds `rust-srec-vapid` (a key generator).
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"mesio-cli\", \"rust-srec\"]\ndefault-members = [\"mesio-cli\", \"rust-srec\"]\n");
        $this->member('mesio-cli', 'mesio-cli', '', "\n[[bin]]\nname = \"mesio\"\npath = \"src/main.rs\"\n");
        $this->member('rust-srec', 'rust-srec', 'axum.workspace = true');
        $this->write('rust-srec/src/bin/rust-srec-vapid.rs', "fn main() {}\n");

        $this->assertSame('rust-srec', RustWorkspaceBinary::serving($this->tmpDir));
    }

    public function test_a_server_member_breaks_a_tie_between_two_web_members(): void
    {
        // pley: apps/server and apps/transcoder both link axum; the server is the app.
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"apps/server\", \"apps/transcoder\"]\n");
        $this->member('apps/server', 'pley', "[dependencies.axum]\nversion = \"0.8\"");
        $this->member('apps/transcoder', 'pley-transcoder', 'axum = "0.8"');

        $this->assertSame('pley', RustWorkspaceBinary::serving($this->tmpDir));
    }

    public function test_two_web_members_without_a_server_name_stay_unchosen(): void
    {
        // lightspeed: two axum daemons, neither is the product; the user names the start command.
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"crates/runtime\", \"crates/provider\"]\n");
        $this->member('crates/runtime', 'lightspeed-runtime', 'axum = "0.8"');
        $this->member('crates/provider', 'lightspeed-provider-incus', 'axum = "0.8"');

        $this->assertNull(RustWorkspaceBinary::serving($this->tmpDir));
        $this->assertSame('target/release/app', RustRuntime::binaryPath($this->tmpDir));
    }

    public function test_a_workspace_with_no_web_framework_stays_unchosen(): void
    {
        // zorai, meow-rs, polaris: CLIs, TUIs and daemons; nothing to pick for a web deploy.
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"crates/*\"]\n");
        $this->member('crates/cli', 'zorai', 'clap = "4"');
        $this->member('crates/daemon', 'zorai-daemon', 'tokio = "1"');

        $this->assertNull(RustWorkspaceBinary::serving($this->tmpDir));
    }

    public function test_only_what_cargo_builds_counts(): void
    {
        // Excluded and non-default members are not in target/release.
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"api\", \"admin\", \"old\"]\ndefault-members = [\"api\", \"old\"]\nexclude = [\"old\"]\n");
        $this->member('api', 'shop-api', 'actix-web = "4"');
        $this->member('admin', 'shop-admin', 'axum = "0.8"');
        $this->member('old', 'shop-old', 'rocket = "0.5"');

        $this->assertSame('shop-api', RustWorkspaceBinary::serving($this->tmpDir));
    }

    public function test_a_library_member_on_a_framework_is_not_a_candidate(): void
    {
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"web\", \"routes\"]\n");
        $this->member('web', 'site', 'axum = "0.8"');
        $this->write('routes/Cargo.toml', "[package]\nname = \"routes\"\n\n[dependencies]\naxum = \"0.8\"\n");
        $this->write('routes/src/lib.rs', "\n");

        $this->assertSame('site', RustWorkspaceBinary::serving($this->tmpDir));
    }

    public function test_a_member_outside_the_project_is_not_read(): void
    {
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"../elsewhere\", \"/etc\"]\n");

        $this->assertNull(RustWorkspaceBinary::serving($this->tmpDir));
    }

    public function test_a_crate_root_is_not_a_workspace_pick(): void
    {
        $this->write('Cargo.toml', "[package]\nname = \"fx\"\n\n[workspace]\nmembers = [\"srv\"]\n");
        $this->member('srv', 'srv', 'axum = "0.8"');

        $this->assertSame('target/release/fx', RustRuntime::binaryPath($this->tmpDir));
    }

    public function test_the_start_command_runs_the_serving_member_among_several_binaries(): void
    {
        exec('find . -maxdepth 0 -printf "" 2>/dev/null', $unused, $gnu);
        if ($gnu !== 0) {
            $this->markTestSkipped('needs GNU find (-printf), which the runtime images ship');
        }
        $this->write('Cargo.toml', "[workspace]\nmembers = [\"crates/*\"]\n");
        $this->member('crates/panel', 'relay-panel', 'axum = "0.8"');
        $this->member('crates/node', 'relay-node');
        foreach (['relay-panel', 'relay-node'] as $bin) {
            $this->write('target/release/'.$bin, "#!/bin/sh\necho ran {$bin}\n");
            chmod($this->tmpDir.'/target/release/'.$bin, 0o755);
        }

        exec('cd '.escapeshellarg($this->tmpDir).' && sh -c '.escapeshellarg(RustRuntime::startCommand($this->tmpDir)).' 2>&1', $out, $code);

        $this->assertSame(0, $code);
        $this->assertSame('ran relay-panel', implode("\n", $out));
    }
}
