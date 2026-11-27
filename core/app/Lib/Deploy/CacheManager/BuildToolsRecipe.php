<?php

namespace App\Lib\Deploy\CacheManager;

use App\System\Privileged;

/** {@see BuildToolsImage} as the broker's `build-tools` recipe. */
final class BuildToolsRecipe implements HostImageRecipe
{
    /** @param  list<string>  $packages  sorted, each once */
    public function __construct(
        public readonly string $image,
        public readonly array $packages,
    ) {}

    public function dockerfile(): string
    {
        return RecipeFiles::template('build-tools.stub')->render(['image' => $this->image, 'packages' => implode(' ', $this->packages)]);
    }

    public function buildLine(string $tag, bool $pull): string
    {
        return Privileged::dockerLines()->buildToolsImage($tag, $pull, $this->image, $this->packages);
    }
}
