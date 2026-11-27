<?php

namespace App\System\Privileged;

/**
 * What a Node, command-runtime or site host build runs, as values: the steps of its install and of its build, and what
 * the root broker writes around them on request.
 */
final class BuildCommands
{
    public const COREPACK_ENABLED = 'enable';

    private const COREPACK_SPEC = '/\Apnpm@[0-9]+(?:\.[0-9]+){0,2}\z/';

    /**
     * @param  string  $corepack  '' for none, `enable` for corepack's shims, or the pnpm it prepares as well (`pnpm@9.15.0`)
     * @param  bool  $ciInstallEnv  the install runs with CI set and the git-hook installers off
     * @param  bool  $ignoreYarnPath  the install runs the image's Yarn, not the release the checkout names
     * @param  bool  $keepLockfiles  the checkout's lockfiles come back after an unfrozen install
     * @param  bool  $legacyOpenssl  the build runs with OpenSSL's legacy provider on Node 17 and later
     * @param  list<BuildStep>  $install
     * @param  list<BuildStep>  $build
     */
    public function __construct(
        public readonly string $corepack,
        public readonly bool $ciInstallEnv,
        public readonly bool $ignoreYarnPath,
        public readonly bool $keepLockfiles,
        public readonly bool $legacyOpenssl,
        public readonly array $install,
        public readonly array $build,
    ) {
        if ($corepack !== '' && $corepack !== self::COREPACK_ENABLED && preg_match(self::COREPACK_SPEC, $corepack) !== 1) {
            throw InvalidArgument::of('corepack', $corepack);
        }
    }

    public function runsNothing(): bool
    {
        return $this->install === [] && $this->build === [];
    }

    public function withLegacyOpenssl(): self
    {
        return new self($this->corepack, $this->ciInstallEnv, $this->ignoreYarnPath, $this->keepLockfiles, true, $this->install, $this->build);
    }

    public function withKeptLockfiles(): self
    {
        return new self($this->corepack, $this->ciInstallEnv, $this->ignoreYarnPath, true, $this->legacyOpenssl, $this->install, $this->build);
    }

    /**
     * The corepack and environment options, in the order the broker reads them.
     *
     * @return list<string>
     */
    public function jsValues(): array
    {
        return [$this->corepack, $this->ciInstallEnv ? 'ci-install-env' : '', $this->ignoreYarnPath ? 'ignore-yarn-path' : ''];
    }
}
