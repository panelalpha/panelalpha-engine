<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\PlatformProbe;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * Whether an Astro project builds a Node server rather than HTML: `@astrojs/node`, `output: server`/`hybrid`,
 * or a `start` script that is not the local preview.
 */
final class AstroSsrProbe implements PlatformProbe
{
    private const STATIC_OUTPUT = '/\boutput\s*:\s*[\'"]static[\'"]/';

    private const SERVER_OUTPUT = '/\boutput\s*:\s*[\'"](server|hybrid)[\'"]/';

    public function id(): string
    {
        return 'astro-ssr';
    }

    /**
     * An explicit `output: 'static'` of the config's own, for every build, settles it whatever else is present;
     * `start: astro dev` is only the preview.
     */
    public function evaluate(ProjectContext $context): bool|array
    {
        $config = JsConfigText::of($context->configContents('astro.config') ?? '');

        if ($config->ownMatches(self::STATIC_OUTPUT) !== []) {
            return false;
        }

        if ($context->hasDep('@astrojs/node') || $config->ownMatches(self::SERVER_OUTPUT) !== []) {
            return true;
        }

        $start = $context->script('start');

        return $start !== '' && preg_match('/\bastro\s+(dev|preview)\b/', $start) !== 1;
    }
}
