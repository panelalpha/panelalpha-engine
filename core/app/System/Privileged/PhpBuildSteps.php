<?php

namespace App\System\Privileged;

/** What a host PHP build runs, as values: the broker owns the script around the project's own commands. */
final class PhpBuildSteps
{
    /**
     * @param  string  $install  the manifest's dependency command, '' for the default when $hasComposer
     * @param  string  $build  the manifest's asset commands
     * @param  string  $phpMinor  the minor Composer is pinned to, '' for none
     * @param  bool  $pluginsRestricted  Composer reads the engine's runtime manifest
     * @param  list<string>  $classmapDirs  autoload classmap directories the checkout may lack
     */
    public function __construct(
        public readonly string $install,
        public readonly string $build,
        public readonly bool $hasComposer,
        public readonly string $phpMinor,
        public readonly bool $lockPhpContradicted,
        public readonly bool $pluginsRestricted,
        public readonly bool $mirrorLock,
        public readonly bool $mergesManifests,
        public readonly array $classmapDirs,
    ) {}
}
