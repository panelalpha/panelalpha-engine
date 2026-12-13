<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Platform\Runtime\RustBuildTools;

/**
 * The Rust build image plus the apt packages and rustup components builds need ({@see RustBuildTools}), built
 * once per set on the host for the host compile only; the tag fingerprints the Dockerfile.
 */
final class RustBuildToolsImage
{
    use FingerprintedTag;

    public const REPOSITORY = 'panelalpha/build-rust';

    /**
     * @param  list<string>  $packages
     * @param  list<string>  $components
     */
    public static function tag(string $image, array $packages, array $components = []): ?string
    {
        $dockerfile = self::dockerfile($image, $packages, $components);
        if ($dockerfile === null) {
            return null;
        }

        return self::fingerprintedTag($image, $dockerfile);
    }

    /**
     * Null for an unsafe image reference, nothing to add, a package name apt would not accept or a component
     * rustup would not.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $components
     */
    public static function dockerfile(string $image, array $packages, array $components = []): ?string
    {
        return BuildToolsImage::dockerfile($image, $packages, $components);
    }

    /**
     * @param  list<string>  $packages
     * @param  list<string>  $components
     */
    public static function recipe(string $image, array $packages, array $components = []): ?BuildToolsRecipe
    {
        return BuildToolsImage::recipe($image, $packages, $components);
    }
}
