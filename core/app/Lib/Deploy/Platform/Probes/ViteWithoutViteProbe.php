<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\PlatformProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * A root whose build would be the platform's own `npx vite build` while the project installs no `vite` to run:
 * the config is there and the package is not (Vite+ ships the same config through `vite-plus`, whose binary is
 * `vp`), so nothing puts `vite` on the build's PATH and every deploy dies on `sh: 1: vite: not found`.
 *
 * A project with its own `build` (or `build-only`) script is left alone: that script decides what runs, and
 * {@see ViteNotTheBuildProbe} covers the one that is not Vite. Read by the Vite platform's `none:` list.
 */
final class ViteWithoutViteProbe implements PlatformProbe
{
    public function id(): string
    {
        return 'vite-without-vite';
    }

    public function evaluate(ProjectContext $context): bool
    {
        if ($context->script('build') !== '' || $context->script('build-only') !== '') {
            return false;
        }

        return ! $context->hasDep('vite');
    }
}
