<?php

namespace App\Lib\Deploy\CacheManager;

/**
 * One of our host images as its Dockerfile, which names the image, checks a published copy and is what the host builds.
 */
interface HostImageRecipe
{
    public function dockerfile(): string;
}
