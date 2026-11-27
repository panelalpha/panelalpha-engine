<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Platform\Runtime\RustBuildTools;

/**
 * The Rust build image plus the apt packages build scripts need ({@see RustBuildTools}), built once per
 * package set on the host for the host compile only; the tag fingerprints the Dockerfile.
 */
final class RustBuildToolsImage
{
    use FingerprintedTag;

    public const REPOSITORY = 'panelalpha/build-rust';

    /** @param list<string> $packages */
    public static function tag(string $image, array $packages): ?string
    {
        $dockerfile = self::dockerfile($image, $packages);
        if ($dockerfile === null) {
            return null;
        }

        return self::fingerprintedTag($image, $dockerfile);
    }

    /**
     * Null for an unsafe image reference, no packages, or a package name apt
     * would not accept.
     *
     * @param  list<string>  $packages
     */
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
