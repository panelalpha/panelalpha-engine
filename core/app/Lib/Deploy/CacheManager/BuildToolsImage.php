<?php

namespace App\Lib\Deploy\CacheManager;

/**
 * A build image plus the apt packages a compile needs and the image does not carry. The host compile runs one
 * `docker run` as the account's uid, so it cannot apt-get them itself: the packages have to come baked into an
 * image built on the host, one per package set, cached by the fingerprint in its tag.
 */
final class BuildToolsImage
{
    /**
     * Null for an unsafe image reference, no packages, or a package name apt would not accept.
     *
     * @param  list<string>  $packages
     */
    public static function dockerfile(string $image, array $packages): ?string
    {
        return self::recipe($image, $packages)?->dockerfile();
    }

    /**
     * The broker's `build-tools` recipe for it, null as {@see dockerfile()} is.
     *
     * @param  list<string>  $packages
     */
    public static function recipe(string $image, array $packages): ?BuildToolsRecipe
    {
        $image = trim($image);
        if (! ImageTransfer::isSafeImageRef($image) || $packages === []) {
            return null;
        }
        foreach ($packages as $package) {
            if (preg_match('/^[a-z0-9][a-z0-9.+-]*$/', $package) !== 1) {
                return null;
            }
        }
        $packages = array_values(array_unique($packages));
        sort($packages);

        return new BuildToolsRecipe($image, $packages);
    }
}
