<?php

namespace App\Lib\Deploy\CacheManager;

/**
 * One of our host images as the root broker's recipe and its values: the broker renders the Dockerfile and builds it,
 * core renders the same text only to name the image or check a published copy.
 */
interface HostImageRecipe
{
    /** The Dockerfile the broker builds, byte for byte. */
    public function dockerfile(): string;

    /** The broker line that builds it on the host under $tag. */
    public function buildLine(string $tag, bool $pull): string;
}
