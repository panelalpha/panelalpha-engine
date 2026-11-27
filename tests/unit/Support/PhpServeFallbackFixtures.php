<?php

namespace Tests\Support;

use App\Lib\Deploy\CacheManager\PhpBaseImage;
use App\Lib\Deploy\CacheManager\PhpBaseRecipe;

trait PhpServeFallbackFixtures
{
    private function script(): string
    {
        return PhpBaseRecipe::asset(PhpBaseImage::SERVE_ASSET);
    }
}
