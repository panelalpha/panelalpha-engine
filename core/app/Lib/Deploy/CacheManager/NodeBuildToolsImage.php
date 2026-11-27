<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;

/**
 * The bun build image plus the node-gyp toolchain ({@see HostNodeBuild::TOOLCHAIN_PACKAGES}), built once per
 * package set on the host for the host compile only; the tag fingerprints the Dockerfile. The app still runs the
 * stock image, and `oven/bun` publishes no full variant, so the packages cannot come from the tag itself.
 */
final class NodeBuildToolsImage
{
    use FingerprintedTag;

    public const REPOSITORY = 'panelalpha/build-node-tools';

    /** @param list<string> $packages */
    public static function tag(string $image, array $packages): ?string
    {
        $dockerfile = self::dockerfile($image, $packages);
        if ($dockerfile === null) {
            return null;
        }

        return self::fingerprintedTag($image, $dockerfile);
    }

    /** @param list<string> $packages */
    public static function dockerfile(string $image, array $packages): ?string
    {
        return BuildToolsImage::dockerfile($image, $packages);
    }

    /** @param list<string> $packages */
    public static function recipe(string $image, array $packages): ?BuildToolsRecipe
    {
        return BuildToolsImage::recipe($image, $packages);
    }
}
