<?php

namespace App\Lib\Deploy\Platform\Dockerfile;

use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;

/**
 * Puts in the builder image what the slim base images ship without: git, for content pipelines
 * (content-collections, next-sitemap, …) that shell out to `git log`, and — where the install compiles a
 * dependency — the python3, make and g++ that `node-gyp rebuild` needs. One apt or apk layer, since both are
 * wanted together and the layer is cached with the image.
 */
final class BuildPrerequisites
{
    private const GIT = ['git'];

    /** @param  list<string>  $extra */
    public static function command(string $baseImage, array $extra = []): string
    {
        $packages = implode(' ', array_values(array_unique(array_merge(self::GIT, $extra))));

        return self::isAlpine($baseImage)
            ? "apk add --no-cache {$packages}"
            : "apt-get update && apt-get install -y --no-install-recommends {$packages}"
                .' && rm -rf /var/lib/apt/lists/*';
    }

    /**
     * The layer for $baseImage: git, plus the node-gyp toolchain when $baseImage cannot already have it and this
     * project's install compiles something.
     */
    public static function forImage(string $baseImage, string $projectDir): string
    {
        return self::command(
            $baseImage,
            HostNodeBuild::needsBuildToolchain($baseImage, $projectDir) ? HostNodeBuild::TOOLCHAIN_PACKAGES : []
        );
    }

    private static function isAlpine(string $baseImage): bool
    {
        return str_contains(strtolower($baseImage), 'alpine');
    }
}
