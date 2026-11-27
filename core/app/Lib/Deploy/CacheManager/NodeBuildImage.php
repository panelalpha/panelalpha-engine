<?php

namespace App\Lib\Deploy\CacheManager;

/**
 * A toolchain image (gradle, maven) with node, npm, corepack, yarn 1 and pnpm copied in, for a host build that
 * shells out to npm: its single `docker run` has no Dockerfile to add Node to. The app still runs the stock image.
 */
final class NodeBuildImage
{
    use FingerprintedTag;

    public const REPOSITORY = 'panelalpha/build-node';

    /**
     * Null when either reference is not one we would put in a Dockerfile; the Dockerfile fingerprint in the tag
     * keeps another toolchain and Node pair's image from being served.
     */
    public static function tag(string $image, string $nodeImage): ?string
    {
        $dockerfile = self::dockerfile($image, $nodeImage);
        if ($dockerfile === null) {
            return null;
        }

        return self::fingerprintedTag($image, $dockerfile);
    }

    /**
     * Copies the three directories the official Node images keep node in; the RUN fails this image, not the build,
     * when node cannot start on the toolchain's libc. corepack (not in 25+) puts pnpm on PATH for node-gradle.
     * Node 25+ links libatomic.so.1, which the Ubuntu maven and gradle images lack: added for the copied node and
     * for one a build plugin downloads itself (frontend-maven-plugin, node-gradle `download = true`).
     */
    public static function dockerfile(string $image, string $nodeImage): ?string
    {
        return self::recipe($image, $nodeImage)?->dockerfile();
    }

    /** The broker's `node-build` recipe for it, or null for a reference we would not put in a Dockerfile. */
    public static function recipe(string $image, string $nodeImage): ?NodeBuildRecipe
    {
        $image = trim($image);
        $nodeImage = trim($nodeImage);
        if (! ImageTransfer::isSafeImageRef($image) || ! ImageTransfer::isSafeImageRef($nodeImage)) {
            return null;
        }

        return new NodeBuildRecipe($image, $nodeImage);
    }
}
