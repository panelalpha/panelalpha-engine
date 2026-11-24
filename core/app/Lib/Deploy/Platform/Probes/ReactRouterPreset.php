<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * A platform preset in react-router.config, which moves the server build where only that platform runs it:
 * `vercelPreset()` writes build/server/nodejs_*, and react-router-serve finds no build/server/index.js.
 */
final class ReactRouterPreset
{
    /** Presets whose server build only their own platform can run, by the package exporting them. */
    private const PLATFORM_ONLY = ['@vercel/react-router' => 'Vercel'];

    /** @return ?array{preset: string, message: string} */
    public static function refusal(ProjectContext $context): ?array
    {
        $config = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', (string) $context->configContents('react-router.config'));
        if (preg_match('/\bpresets\s*:\s*\[\s*([A-Za-z_$][\w$]*)?/', $config, $presets) !== 1) {
            return null;
        }
        foreach (self::PLATFORM_ONLY as $package => $platform) {
            if (preg_match('~(?:\bfrom|\bimport|\brequire\s*\()\s*[\'"]'.preg_quote($package, '~').'(?:/[^\'"]*)?[\'"]~', $config) !== 1) {
                continue;
            }
            $preset = ($presets[1] ?? '') !== '' ? $presets[1].'()' : 'a preset';

            return [
                'preset' => $package,
                'message' => "react-router.config uses {$preset} from {$package}, which builds the server for {$platform} only."
                    .' Remove it from presets to deploy the app here as a Node server.',
            ];
        }

        return null;
    }
}
