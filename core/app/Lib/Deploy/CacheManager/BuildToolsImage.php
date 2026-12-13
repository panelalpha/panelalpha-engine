<?php

namespace App\Lib\Deploy\CacheManager;

/**
 * A build image plus the apt packages and rustup components a compile needs and the image does not carry. The host
 * compile runs one `docker run` as the account's uid, so it cannot apt-get or rustup them itself: they have to come
 * baked into an image built on the host, one per set, cached by the fingerprint in its tag.
 */
final class BuildToolsImage
{
    private const APT_PACKAGE = '/^[a-z0-9][a-z0-9.+-]*$/';

    private const RUSTUP_COMPONENT = '/^[a-z0-9][a-z0-9-]*$/';

    /**
     * Null for an unsafe image reference, nothing to add, a package name apt would not accept or a component
     * rustup would not.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $components
     */
    public static function dockerfile(string $image, array $packages, array $components = []): ?string
    {
        return self::recipe($image, $packages, $components)?->dockerfile();
    }

    /**
     * Its `build-tools` recipe, null as {@see dockerfile()} is.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $components
     */
    public static function recipe(string $image, array $packages, array $components = []): ?BuildToolsRecipe
    {
        $image = trim($image);
        if (! ImageTransfer::isSafeImageRef($image) || ($packages === [] && $components === [])) {
            return null;
        }
        $packages = self::normalised($packages, self::APT_PACKAGE);
        $components = self::normalised($components, self::RUSTUP_COMPONENT);
        if ($packages === null || $components === null) {
            return null;
        }

        return new BuildToolsRecipe($image, $packages, $components);
    }

    /**
     * Sorted and each once, or null when one does not match $pattern.
     *
     * @param  list<string>  $names
     * @return list<string>|null
     */
    private static function normalised(array $names, string $pattern): ?array
    {
        foreach ($names as $name) {
            if (preg_match($pattern, $name) !== 1) {
                return null;
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }
}
