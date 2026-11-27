<?php

namespace App\Lib\Deploy\CacheManager;

use App\System\Privileged;

/** {@see NodeBuildImage} as the broker's `node-build` recipe. */
final class NodeBuildRecipe implements HostImageRecipe
{
    public function __construct(
        public readonly string $image,
        public readonly string $nodeImage,
    ) {}

    public function dockerfile(): string
    {
        return RecipeFiles::template('node-build.stub')->render(['image' => $this->image, 'node_image' => $this->nodeImage]);
    }

    public function buildLine(string $tag, bool $pull): string
    {
        return Privileged::dockerLines()->buildNodeBuildImage($tag, $pull, $this->image, $this->nodeImage);
    }
}
