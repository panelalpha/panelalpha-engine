<?php

namespace App\Lib\Deploy\CacheManager;

use App\System\Privileged;

/** {@see RuntimeBaseImage} as the broker's `ruby-base` or `python-base` recipe. */
final class RuntimeBaseRecipe implements HostImageRecipe
{
    /** @param  list<string>  $packages  normalised */
    public function __construct(
        public readonly string $runtime,
        public readonly string $image,
        public readonly array $packages,
    ) {}

    public function dockerfile(): string
    {
        return RecipeFiles::template($this->runtime.'-base.stub')->render([
            $this->runtime.'_image' => $this->image,
            'packages' => implode(' ', $this->packages),
        ]);
    }

    public function buildLine(string $tag, bool $pull): string
    {
        $lines = Privileged::dockerLines();

        return $this->runtime === 'ruby'
            ? $lines->buildRubyBaseImage($tag, $pull, $this->image, $this->packages)
            : $lines->buildPythonBaseImage($tag, $pull, $this->image, $this->packages);
    }
}
