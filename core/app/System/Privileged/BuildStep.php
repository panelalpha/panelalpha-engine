<?php

namespace App\System\Privileged;

use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;

/**
 * One step of a host build's install or build, as the root broker reads it: the project's own command, or a step the
 * broker writes itself from values (a Go build, the artisan publishes), either allowed to fail on its own.
 */
final class BuildStep
{
    public const COMMAND = 'command';

    public const KEEP_LOCKFILES = 'keep-lockfiles';

    public const PUBLISH = 'publish';

    public const GO = 'go';

    public const PYTHON = 'python';

    public const RUST_PACKAGES = 'rust-packages';

    public const CARGO_LOCKED = 'cargo-locked';

    public const GRADLE_WRAPPER = 'gradle-wrapper';

    public const JAVA_ARTIFACT = 'java-artifact';

    private const PYTHON_INSTALLS = ['requirements', 'pipenv-sync', 'pipenv-deploy', 'poetry', 'uv', 'venv', 'project'];

    private const UV_GROUP = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/';

    private const ARTISAN_PUBLISHES = ['vendor:publish', 'filament:assets'];

    private const ARTISAN_WORD = '~\A[A-Za-z0-9_=:./\\\\-]+\z~';

    private const GO_OUTPUT = '/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/';

    private const GO_DIRECTORY = '~\A[A-Za-z0-9_][A-Za-z0-9_.+@-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.+@-]*)*\z~';

    /** @param  list<string>  $values */
    private function __construct(
        public readonly string $kind,
        public readonly array $values,
        public readonly bool $optional = false,
    ) {}

    /** A command as the project, its manifest or a recipe wrote it: one line, never an option. */
    public static function command(string $run): self
    {
        return new self(self::COMMAND, [Arguments::operand($run)]);
    }

    /**
     * An install of the project's own that may rewrite the lockfiles, run between a copy of the checkout's lockfiles and
     * their return; its leading `KEY=value` words stay outside, and the install itself holds no single quote.
     */
    public static function keepingLockfiles(string $run): self
    {
        if (str_contains(HostNodeBuild::stripLeadingEnvAssignments($run), "'")) {
            throw InvalidArgument::of('install keeping the lockfiles', $run);
        }

        return new self(self::KEEP_LOCKFILES, [Arguments::operand($run)]);
    }

    /**
     * Artisan publishes the project registers, each its command and allow-listed words
     * (`vendor:publish --tag=laravel-assets --force`); the broker logs each and lets it fail on its own.
     *
     * @param  list<string>  $publishes
     */
    public static function publish(array $publishes): self
    {
        return new self(self::PUBLISH, [(string) count($publishes), ...array_map(self::artisanPublish(...), $publishes)]);
    }

    /**
     * `go build` of $package into $output, CGO on for a module graph that compiles C; $ambiguous are the main packages
     * $package was picked among, which the build names.
     *
     * @param  list<string>  $ambiguous
     */
    public static function go(string $output, string $package, bool $cgo, array $ambiguous): self
    {
        return new self(self::GO, [
            self::matching(self::GO_OUTPUT, 'Go output', $output),
            self::goPackage($package),
            $cgo ? 'cgo' : '',
            (string) count($ambiguous),
            ...array_map(static fn (string $dir): string => self::matching(self::GO_DIRECTORY, 'Go package directory', $dir), $ambiguous),
        ]);
    }

    /**
     * The project's virtualenv in `.venv` and what is installed into it: its requirements.txt, Pipfile (`sync` with its
     * lock, `install --deploy` without), poetry's dependencies, uv's lock (with $uvGroup or every group, the project
     * itself when $uvProject), nothing, or the project with pip.
     */
    public static function python(string $install, string $uvGroup = '', bool $uvAllGroups = false, bool $uvProject = false): self
    {
        if (! in_array($install, self::PYTHON_INSTALLS, true)) {
            throw InvalidArgument::of('Python install', $install);
        }
        if ($uvGroup !== '') {
            self::matching(self::UV_GROUP, 'uv group', $uvGroup);
        }
        if (($install !== 'uv' && ($uvGroup !== '' || $uvAllGroups || $uvProject)) || ($uvGroup !== '' && $uvAllGroups)) {
            throw InvalidArgument::of('Python install', $install);
        }

        return new self(self::PYTHON, [$install, $uvGroup, $uvAllGroups ? 'all-groups' : '', $uvProject ? 'project' : '']);
    }

    /** The compiler, make and the OpenSSL headers common crates link, when the image lacks them and apt-get works. */
    public static function rustPackages(): self
    {
        return new self(self::RUST_PACKAGES, []);
    }

    /** `cargo build --release` from Cargo.lock, again without it when the lock does not resolve. */
    public static function cargoLocked(): self
    {
        return new self(self::CARGO_LOCKED, []);
    }

    /** The project's own Gradle wrapper, made executable, assembling without a daemon. */
    public static function gradleWrapper(): self
    {
        return new self(self::GRADLE_WRAPPER, []);
    }

    /** A Java build that produced no jar fails, naming a WAR it produced instead; a repository describing its own deploy passes. */
    public static function javaArtifact(): self
    {
        return new self(self::JAVA_ARTIFACT, []);
    }

    /** The same step, its failure not failing the build. */
    public function optional(): self
    {
        return new self($this->kind, $this->values, true);
    }

    /**
     * In the order the broker reads them.
     *
     * @return list<string>
     */
    public function toValues(): array
    {
        return [$this->kind, $this->optional ? 'optional' : '', ...$this->values];
    }

    /**
     * @param  list<self>  $steps
     * @return list<string>
     */
    public static function listed(array $steps): array
    {
        return [(string) count($steps), ...array_merge(...array_map(static fn (self $step): array => $step->toValues(), $steps))];
    }

    private static function artisanPublish(string $publish): string
    {
        $words = explode(' ', $publish);
        if (! in_array($words[0], self::ARTISAN_PUBLISHES, true)
            || array_filter($words, static fn (string $word): bool => preg_match(self::ARTISAN_WORD, $word) !== 1) !== []) {
            throw InvalidArgument::of('artisan publish', $publish);
        }

        return $publish;
    }

    private static function goPackage(string $package): string
    {
        if ($package !== '.' && (! str_starts_with($package, './') || preg_match(self::GO_DIRECTORY, substr($package, 2)) !== 1)) {
            throw InvalidArgument::of('Go package', $package);
        }

        return $package;
    }

    private static function matching(string $pattern, string $kind, string $value): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw InvalidArgument::of($kind, $value);
        }

        return $value;
    }
}
