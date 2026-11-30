<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\AccountHomeRead;

/**
 * Build tools a Rust project's build scripts call that `rust:1-bookworm` lacks, read from Cargo.lock
 * and .cargo/config; a host compile cannot apt-get, and a package too many beats a failed build.
 *
 * Two kinds: a tool the script runs (`protoc`, `cmake`, `capnp`, `clang++`) and a system library it
 * probes with pkg-config (`alsa-sys` needs `alsa.pc`, not just the runtime `libasound.so.2`). A third kind is
 * not an apt package at all: a project's own build script that runs npm or pnpm ({@see nodeImageFor()}).
 */
final class RustBuildTools
{
    /** Cargo.lock package name => apt packages its build script needs. */
    private const CRATES = [
        'prost-build' => ['protobuf-compiler', 'libprotobuf-dev'],
        'tonic-build' => ['protobuf-compiler', 'libprotobuf-dev'],
        'tonic-prost-build' => ['protobuf-compiler', 'libprotobuf-dev'],
        'cmake' => ['cmake'],
        'bindgen' => ['clang', 'libclang-dev'],
        'clang-sys' => ['clang', 'libclang-dev'],

        // -sys crates whose build script needs the library's headers and .pc file.
        // Their runtime soname is a separate problem: {@see RustRuntimeLibraries}
        // bundles it from this image into the slim runtime one.
        'alsa-sys' => ['libasound2-dev'],
        'libdbus-sys' => ['libdbus-1-dev'],
        'libudev-sys' => ['libudev-dev'],
        'raugeas_sys' => ['libaugeas-dev'],

        // PipeWire's headers, which the `pipewire` crate wraps. A media crate can link
        // it headless (recording or streaming needs no window), and the server it talks
        // to is checked at run time, so the build is worth having.
        'libspa-sys' => ['libpipewire-0.3-dev'],

        // Scripts that shell out to a tool cargo never provides.
        'capnpc' => ['capnproto'],
        'webrtc-sys' => ['clang'],

        // Deliberately unmapped: gdk-sys/gtk-sys/webkit2gtk-sys/soup3-sys/sdl2-sys come from a
        // desktop GUI a server cannot serve (GTK+WebKitGTK add ~1 GB, and both it and SDL2
        // need a display), and btls-sys wants a newer `go` than bookworm's 1.19 (measured:
        // BoringSSL's go.mod states 1.25.8). DeployFailureExplainer names both cases for the
        // user (`rust-build-script-desktop-toolkit`, `rust-build-script-boringssl-prefix`).
    ];

    /**
     * A JS package manager as a `build.rs` names it: `Command::new("npm")`, `sh -c "pnpm install"`,
     * `npm --prefix frontend ci`. `rust:1-bookworm` carries no Node at all, which apt cannot answer with a
     * package: {@see nodeImageFor()} copies one in instead.
     */
    private const BUILD_SCRIPT_JS_TOOL = '/(["\'])(?:npm|npx|pnpm|yarn|corepack|bun)(?:\.cmd)?(?:\1|\s)/';

    /** Build scripts are small; anything bigger is not one. */
    private const MAX_BUILD_SCRIPT_BYTES = 1048576;

    /** `-fuse-ld=` value => apt package. */
    private const LINKERS = [
        'mold' => 'mold',
        'lld' => 'lld',
    ];

    /**
     * @return list<string> apt packages, sorted, empty when the stock image will do
     */
    public static function packages(string $projectDir): array
    {
        $dir = rtrim($projectDir, '/');
        $packages = [];

        $lock = AccountHomeRead::contents($dir.'/Cargo.lock');
        if (is_string($lock)) {
            $packages = self::withCratePackages($packages, $lock);
        }

        foreach (['/.cargo/config.toml', '/.cargo/config'] as $file) {
            $config = AccountHomeRead::contents($dir.$file);
            if (! is_string($config)) {
                continue;
            }
            $packages = self::withLinkerPackages($packages, $config);
        }

        $packages = array_keys($packages);
        sort($packages);

        return $packages;
    }

    /**
     * The Node image a Rust build needs beside cargo, or null: a project's own build script runs a JS package
     * manager (ccteam-web's `npm install`, bifrost-admin's `pnpm`), and `rust:1-bookworm` has no node, npm or
     * pnpm. {@see HostCompile::rustCompileImage()} copies the Node toolchain in, as a Java build that runs npm
     * gets one.
     */
    public static function nodeImageFor(string $projectDir): ?string
    {
        $root = rtrim($projectDir, '/');
        if ($root === '' || ! is_dir($root)) {
            return null;
        }

        foreach (self::buildScripts($root) as $path) {
            if (! is_file($path) || (int) @filesize($path) > self::MAX_BUILD_SCRIPT_BYTES) {
                continue;
            }
            $contents = AccountHomeRead::contents($path);
            if (is_string($contents) && preg_match(self::BUILD_SCRIPT_JS_TOOL, $contents) === 1) {
                return NodeRuntime::imageFor($root);
            }
        }

        return null;
    }

    /**
     * `build.rs` at the root and in the workspace members a crate lives in (`crates/web/build.rs`), three
     * levels down at most: a workspace lists its members, not a tree.
     *
     * @return list<string>
     */
    private static function buildScripts(string $root): array
    {
        $paths = [];
        foreach (['/', '/*/', '/*/*/', '/*/*/*/'] as $depth) {
            foreach (glob($root.$depth.'build.rs') ?: [] as $path) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param  array<string, true>  $packages
     * @return array<string, true>
     */
    private static function withCratePackages(array $packages, string $lock): array
    {
        if (preg_match_all('/^name\s*=\s*"([A-Za-z0-9_-]+)"/m', $lock, $m) > 0) {
            foreach (array_unique($m[1]) as $crate) {
                foreach (self::CRATES[$crate] ?? [] as $package) {
                    $packages[$package] = true;
                }
            }
        }

        return $packages;
    }

    /**
     * @param  array<string, true>  $packages
     * @return array<string, true>
     */
    private static function withLinkerPackages(array $packages, string $config): array
    {
        if (preg_match_all('/-fuse-ld=([a-z]+)/', $config, $m) > 0) {
            foreach ($m[1] as $linker) {
                if (isset(self::LINKERS[$linker])) {
                    $packages[self::LINKERS[$linker]] = true;
                }
            }
        }
        if (preg_match('/^\s*linker\s*=\s*"(?:[^"]*\/)?clang(?:\+\+)?"/m', $config) === 1) {
            $packages['clang'] = true;
        }

        return $packages;
    }
}
