<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\PlatformManifest;

/**
 * A static site built by a generator that is not a Node package (Hugo, Jekyll): its nginx manifest names the
 * generator's image, and the site compiles there instead of in Node.
 */
final class SiteGeneratorBuild
{
    /** @param  array<string, mixed>  $decision */
    public static function image(array $decision): ?string
    {
        if (($decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NGINX) {
            return null;
        }
        $image = trim((string) ($decision['image'] ?? ''));

        return $image === '' ? null : $image;
    }

    public static function declaredBy(PlatformManifest $manifest): bool
    {
        return $manifest->runtime === PlatformManifest::RUNTIME_NGINX && $manifest->image !== null;
    }
}
