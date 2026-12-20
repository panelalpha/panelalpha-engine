<?php

namespace App\Lib\Deploy\Env;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Compose\ComposeFileInspector;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * The `.env` files a checkout is missing and cannot start without: from a `.env.example`
 * ({@see EnvTemplates}) a few levels deep, from compose's `env_file:` (empty if need be), and `.env.local`.
 *
 * A stack that ships only a variant template (`.env.selfhost.example`) gets the same treatment, once
 * that template names the env file the compose file asks for.
 */
final class EnvExampleCopies
{
    private const MAX_DEPTH = 3;

    private const ENV = '.env';

    private const EXAMPLE = '.env.example';

    private const LOCAL = '.env.local';

    private const LOCAL_EXAMPLE = '.env.local.example';

    /** `<file>.example` and its siblings: a template for exactly that file. */
    private const OWN_TEMPLATE_SUFFIXES = ['.example', '.sample', '.template', '.dist'];

    /**
     * Directories that never hold a project's own configuration, and are big.
     *
     * @var array<string, true>
     */
    private const SKIP_DIRS = [
        '.git' => true,
        '.next' => true,
        '.panelalpha' => true,
        '.turbo' => true,
        '.venv' => true,
        '__pycache__' => true,
        'coverage' => true,
        'dist' => true,
        'node_modules' => true,
        'vendor' => true,
    ];

    /** Files that mention `.env.local` when a framework expects one. */
    private const LOCAL_MARKERS = [
        'package.json',
        'content-collections.ts',
        'next.config.ts',
        'next.config.mjs',
        'next.config.js',
    ];

    /** The Dockerfiles a Dockerfile deploy builds from the project root ({@see dockerfileCopiesEnvLocal()}). */
    private const ROOT_DOCKERFILES = ['Dockerfile', 'Containerfile'];

    /**
     * @return list<array{example: string, dest: string, relative: string}>
     */
    public static function for(string $projectDir): array
    {
        return array_values(self::collect($projectDir, false));
    }

    /**
     * Where every copy {@see for()} makes lands, including the ones already made (Engine Artifacts).
     *
     * @return list<string> project-relative paths of files that exist
     */
    public static function made(string $projectDir): array
    {
        $made = [];
        foreach (self::collect($projectDir, true) as $dest => $copy) {
            if (is_file($dest)) {
                $made[] = $copy['relative'];
            }
        }

        return $made;
    }

    /**
     * @return array<string, array{example: string, dest: string, relative: string}>
     */
    public static function local(string $projectDir): array
    {
        return self::localCopy($projectDir, false);
    }

    /**
     * First writer wins: a sibling example beats the root one, and both beat creating the file empty.
     *
     * @return array<string, array{example: string, dest: string, relative: string}>
     */
    private static function collect(string $projectDir, bool $includeMade): array
    {
        $projectDir = rtrim($projectDir, '/');
        if ($projectDir === '' || ! is_dir($projectDir)) {
            return [];
        }

        $copies = [];
        $declared = self::declaredEnvFiles($projectDir);
        $variant = self::variantTemplate($projectDir, $declared);
        self::collectExamples($projectDir, '', 0, $copies, $includeMade, $variant);
        $copies += self::composeDeclared($projectDir, $includeMade, $variant);
        $copies += self::localCopy($projectDir, $includeMade);

        return $copies;
    }

    /**
     * @return array<string, array{example: string, dest: string, relative: string}>
     */
    private static function localCopy(string $projectDir, bool $includeMade): array
    {
        $projectDir = rtrim($projectDir, '/');
        $dest = $projectDir.'/'.self::LOCAL;
        if ($projectDir === '' || ! is_dir($projectDir) || (! $includeMade && is_file($dest))) {
            return [];
        }

        $source = self::localSource($projectDir);

        return $source === null ? [] : [$dest => self::copy($source, $dest, self::LOCAL)];
    }

    /** Asked with is_file(), not attempted: `@` does not silence the error handler. */
    public static function mentionsEnvLocal(string $projectDir): bool
    {
        $projectDir = rtrim($projectDir, '/');
        foreach (self::LOCAL_MARKERS as $name) {
            $path = $projectDir.'/'.$name;
            if (! is_file($path)) {
                continue;
            }
            $raw = AccountHomeRead::contents($path);
            if (is_string($raw) && str_contains($raw, self::LOCAL)) {
                return true;
            }
        }

        return self::dockerfileCopiesEnvLocal($projectDir);
    }

    /**
     * A Dockerfile built from the project root that copies `.env.local` into the image (lipi: `COPY .env.local
     * .env.production`): the file is gitignored, so without a copy from the template the build stops at that line with
     * "not found". Only a source counts — `COPY .env.example .env.local` writes it — and not a copy from another stage.
     */
    private static function dockerfileCopiesEnvLocal(string $projectDir): bool
    {
        $dockerfiles = [
            ...array_map(static fn (string $name): string => $projectDir.'/'.$name, self::ROOT_DOCKERFILES),
            ...ComposeFileInspector::rootContextBuildDockerfiles($projectDir),
        ];
        foreach (array_unique($dockerfiles) as $path) {
            if (! is_file($path)) {
                continue;
            }
            $raw = AccountHomeRead::contents($path);
            if (is_string($raw) && self::copiesEnvLocal($raw)) {
                return true;
            }
        }

        return false;
    }

    private static function copiesEnvLocal(string $dockerfile): bool
    {
        // Continuation lines joined, so a COPY split over several lines is read as one instruction.
        $joined = (string) preg_replace('/\\\\[ \t]*\r?\n/', ' ', $dockerfile);
        if (preg_match_all('/^[ \t]*(?:COPY|ADD)[ \t]+(.+)$/mi', $joined, $m) === 0) {
            return false;
        }
        foreach ($m[1] as $arguments) {
            if (preg_match('/(?:^|\s)--from=/i', $arguments) === 1) {
                continue;
            }
            // Sources only: every word but the last (shell form) or every element but the last (JSON form).
            $words = str_starts_with(ltrim($arguments), '[')
                ? (array) (json_decode(trim($arguments), true) ?? [])
                : (preg_split('/\s+/', trim($arguments)) ?: []);
            $words = array_values(array_filter(
                $words,
                static fn ($word): bool => is_string($word) && ! str_starts_with($word, '--')
            ));
            foreach (array_slice($words, 0, -1) as $source) {
                if (preg_replace('#^(?:\./)+#', '', $source) === self::LOCAL) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function localSource(string $projectDir): ?string
    {
        $localExample = $projectDir.'/'.self::LOCAL_EXAMPLE;
        if (is_file($localExample)) {
            return $localExample;
        }
        if (! self::mentionsEnvLocal($projectDir)) {
            return null;
        }

        $example = EnvTemplates::first(static fn (string $name): bool => is_file($projectDir.'/'.$name)) ?? self::EXAMPLE;
        foreach ([$projectDir.'/'.self::ENV, $projectDir.'/'.$example] as $source) {
            if (is_file($source)) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{example: string, dest: string, relative: string}>  $copies
     */
    private static function collectExamples(string $projectDir, string $rel, int $depth, array &$copies, bool $includeMade, ?string $variant = null): void
    {
        $dir = $rel === '' ? $projectDir : $projectDir.'/'.$rel;
        $template = EnvTemplates::first(static fn (string $name): bool => is_file($dir.'/'.$name))
            ?? ($rel === '' && $variant !== null ? basename($variant) : self::EXAMPLE);
        foreach ([$template => self::ENV, self::LOCAL_EXAMPLE => self::LOCAL] as $example => $target) {
            $source = $dir.'/'.$example;
            $dest = $dir.'/'.$target;
            if (is_file($source) && ($includeMade || ! is_file($dest))) {
                $copies[$dest] = self::copy($source, $dest, $rel === '' ? $target : $rel.'/'.$target);
            }
        }

        if ($depth < self::MAX_DEPTH) {
            foreach (self::childDirectories($projectDir, $rel, $dir) as $childRel) {
                self::collectExamples($projectDir, $childRel, $depth + 1, $copies, $includeMade);
            }
        }
    }

    /**
     * The stack's own template ({@see EnvTemplates::isVariant()}), when it names the env file the compose
     * file asks for: Ignidash ships `.env.selfhost.example` saying "Copy this file to .env.local" beside a
     * `.env.cloud.example` that names nothing, and two variants are never guessed between.
     *
     * @param  list<string>  $declared  project-relative env files the compose file names
     */
    private static function variantTemplate(string $projectDir, array $declared): ?string
    {
        $variants = [];
        foreach (ProjectContext::entries($projectDir) as $entry) {
            if (EnvTemplates::isVariant($entry) && is_file($projectDir.'/'.$entry)) {
                $variants[] = $projectDir.'/'.$entry;
            }
        }
        sort($variants);
        foreach ($variants as $path) {
            $raw = AccountHomeRead::contents($path);
            if (! is_string($raw)) {
                continue;
            }
            foreach ($declared as $relative) {
                // `.env` itself is named by every template's own text, so it settles nothing.
                if (basename($relative) !== self::ENV && str_contains($raw, basename($relative))) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * Real directories only: a `.env` planned under a committed link to a directory (`crates/x/demo -> ../../demo`)
     * is a write the account-home guard refuses, failing the deploy. The directory it names is walked on its own.
     *
     * @return list<string> project-relative directory paths
     */
    private static function childDirectories(string $projectDir, string $rel, string $dir): array
    {
        $children = [];
        foreach (ProjectContext::entries($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || isset(self::SKIP_DIRS[strtolower($entry)])) {
                continue;
            }
            $childRel = $rel === '' ? $entry : $rel.'/'.$entry;
            $child = $projectDir.'/'.$childRel;
            if (is_dir($child) && ! is_link($child)) {
                $children[] = $childRel;
            }
        }

        return $children;
    }

    /**
     * @return array<string, array{example: string, dest: string, relative: string}>
     */
    private static function composeDeclared(string $projectDir, bool $includeMade, ?string $variant = null): array
    {
        $copies = [];
        foreach (self::declaredEnvFiles($projectDir) as $relative) {
            $dest = $projectDir.'/'.$relative;
            if (($includeMade || ! is_file($dest)) && is_dir(dirname($dest))) {
                $copies[$dest] = self::copy(self::sourceFor($projectDir, $dest, $variant), $dest, $relative);
            }
        }

        return $copies;
    }

    /**
     * @return list<string> project-relative env files the compose file names
     */
    private static function declaredEnvFiles(string $projectDir): array
    {
        $raw = self::composeContents($projectDir);

        return $raw === null ? [] : ComposeEnvFiles::declaredIn($raw);
    }

    private static function composeContents(string $projectDir): ?string
    {
        $path = ComposeFileInspector::firstIn($projectDir);
        $raw = $path !== null && is_readable($path) ? AccountHomeRead::contents($path) : null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * '' means "create the file empty"; the file's own template (`.env.docker.example`) comes first, and
     * the stack's own template last, as it is still better than an empty file.
     */
    private static function sourceFor(string $projectDir, string $dest, ?string $variant = null): string
    {
        $candidates = [
            ...array_map(static fn (string $suffix): string => $dest.$suffix, self::OWN_TEMPLATE_SUFFIXES),
            dirname($dest).'/'.self::EXAMPLE,
            $projectDir.'/'.self::EXAMPLE,
            $projectDir.'/'.self::ENV,
        ];
        if ($variant !== null) {
            $candidates[] = $variant;
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * @return array{example: string, dest: string, relative: string}
     */
    private static function copy(string $example, string $dest, string $relative): array
    {
        return ['example' => $example, 'dest' => $dest, 'relative' => $relative];
    }
}
