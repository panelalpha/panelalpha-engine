<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Metadata\CargoMetadata;
use App\Lib\Deploy\Platform\Metadata\ReadsPackageFiles;

/**
 * The binary a virtual Cargo workspace serves: its root has no `[package]`, so `cargo build --release` leaves
 * one binary per member in target/release and none is named after the project. The pick is the member that
 * depends on a web framework, and only when it is the one such member (a `server`/`web`/`api` member breaks
 * a tie); anything less certain returns null and the start command lists the built binaries instead.
 */
final class RustWorkspaceBinary
{
    use ReadsPackageFiles;

    /** Member names that mark the HTTP side when more than one member links a framework. */
    private const SERVER_WORDS = ['server', 'web', 'api', 'backend', 'http'];

    /** A workspace lists a handful of members; a glob that expands beyond this is not read further. */
    private const MAX_MEMBERS = 64;

    public static function serving(string $projectDir): ?string
    {
        $projectDir = rtrim($projectDir, '/');
        $root = AccountHomeRead::contents($projectDir.'/Cargo.toml');
        if (! is_string($root) || ($workspace = self::tomlSection($root, 'workspace')) === null) {
            return null;
        }

        $serving = [];
        foreach (self::memberDirs($projectDir, $workspace) as $dir) {
            $member = self::member($projectDir.'/'.$dir);
            if ($member !== null && $member['bins'] !== [] && $member['serves']) {
                $serving[$dir] = $member;
            }
        }
        if (count($serving) > 1) {
            $serving = array_filter(
                $serving,
                static fn (array $member, string $dir): bool => self::soundsLikeServer(basename($dir))
                    || self::soundsLikeServer($member['name']),
                ARRAY_FILTER_USE_BOTH
            );
        }
        if (count($serving) !== 1) {
            return null;
        }

        $member = reset($serving);
        if (count($member['bins']) === 1) {
            return $member['bins'][0];
        }

        return in_array($member['name'], $member['bins'], true) ? $member['name'] : null;
    }

    /**
     * What `cargo build` at the root builds: `default-members` when set, else `members` minus `exclude`,
     * with globs expanded, relative to the root and sorted.
     *
     * @return list<string>
     */
    private static function memberDirs(string $projectDir, string $workspace): array
    {
        $patterns = self::tomlList($workspace, 'default-members') ?: self::tomlList($workspace, 'members');
        $excluded = array_map(
            static fn (string $dir): string => trim($dir, '/'),
            self::tomlList($workspace, 'exclude')
        );

        $dirs = [];
        foreach ($patterns as $pattern) {
            $pattern = trim($pattern, '/');
            if ($pattern === '' || $pattern === '.' || str_contains($pattern, '..')) {
                continue;
            }
            foreach (glob($projectDir.'/'.$pattern, GLOB_ONLYDIR) ?: [] as $path) {
                $dirs[] = substr($path, strlen($projectDir) + 1);
            }
        }
        $dirs = array_values(array_unique(array_diff($dirs, $excluded)));
        sort($dirs);

        return array_slice($dirs, 0, self::MAX_MEMBERS);
    }

    /**
     * A member's package name, the binaries it builds and whether it depends on a web framework.
     *
     * @return array{name: string, bins: list<string>, serves: bool}|null
     */
    private static function member(string $dir): ?array
    {
        $toml = AccountHomeRead::contents($dir.'/Cargo.toml');
        if (! is_string($toml) || ($package = self::tomlSection($toml, 'package')) === null) {
            return null;
        }
        $name = self::tomlString($package, 'name');
        if ($name === null) {
            return null;
        }

        return ['name' => $name, 'bins' => self::bins($dir, $toml, $package, $name), 'serves' => self::serves($toml)];
    }

    /**
     * Cargo's binary targets: each `[[bin]]`, then (unless `autobins = false`) `src/main.rs` as the package
     * name and every `src/bin/<name>.rs` or `src/bin/<name>/main.rs`.
     *
     * @return list<string>
     */
    private static function bins(string $dir, string $toml, string $package, string $name): array
    {
        $bins = [];
        $mainClaimed = false;
        if (preg_match_all('/^[ \t]*\[\[bin\]\][ \t]*\r?$(.*?)(?=^[ \t]*\[|\z)/ms', $toml, $tables) > 0) {
            foreach ($tables[1] as $table) {
                $bin = self::tomlString($table, 'name');
                if ($bin !== null) {
                    $bins[] = $bin;
                }
                $mainClaimed = $mainClaimed || preg_match('#^[ \t]*path[ \t]*=[ \t]*["\'](\./)?src/main\.rs["\']#m', $table) === 1;
            }
        }

        if (preg_match('/^[ \t]*autobins[ \t]*=[ \t]*false\b/m', $package) !== 1) {
            if (! $mainClaimed && is_file($dir.'/src/main.rs')) {
                $bins[] = $name;
            }
            foreach (glob($dir.'/src/bin/*.rs') ?: [] as $file) {
                $bins[] = basename($file, '.rs');
            }
            foreach (glob($dir.'/src/bin/*/main.rs') ?: [] as $file) {
                $bins[] = basename(dirname($file));
            }
        }

        return array_values(array_unique($bins));
    }

    /**
     * A web framework in `[dependencies]`, in any spelling: `axum = "0.7"`, `axum = { … }`,
     * `axum.workspace = true` or a `[dependencies.axum]` table.
     */
    private static function serves(string $toml): bool
    {
        $names = implode('|', array_map(
            static fn (string $crate): string => preg_quote($crate, '/'),
            array_keys(CargoMetadata::FRAMEWORKS)
        ));
        if (preg_match('/^[ \t]*\[dependencies\.["\']?('.$names.')["\']?\][ \t]*\r?$/m', $toml) === 1) {
            return true;
        }
        $dependencies = self::tomlSection($toml, 'dependencies');

        return $dependencies !== null
            && preg_match('/^[ \t]*["\']?('.$names.')["\']?[ \t]*[.=]/m', $dependencies) === 1;
    }

    private static function soundsLikeServer(string $name): bool
    {
        $words = preg_split('/[-_.]/', strtolower($name)) ?: [];

        return array_intersect($words, self::SERVER_WORDS) !== [];
    }
}
