<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Template\Template;

/** The Dockerfile of {@see NodeBuildImage}. */
final class NodeBuildRecipe implements HostImageRecipe
{
    public function __construct(
        public readonly string $image,
        public readonly string $nodeImage,
    ) {}

    public function dockerfile(): string
    {
        return Template::named('dockerfile/node-build')->render(['image' => $this->image, 'node_image' => $this->nodeImage]);
    }
}
