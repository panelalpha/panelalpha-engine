<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Template\Template;
use App\System\Privileged\Arguments;

/** The Dockerfile of {@see BuildToolsImage}. */
final class BuildToolsRecipe implements HostImageRecipe
{
    /**
     * @param  list<string>  $packages  sorted, each once
     * @param  list<string>  $components  sorted, each once
     */
    public function __construct(
        public readonly string $image,
        public readonly array $packages,
        public readonly array $components = [],
    ) {}

    public function dockerfile(): string
    {
        return Template::named('dockerfile/build-tools')->render([
            'image' => $this->image,
            'packages' => implode(' ', array_map(Arguments::aptPackage(...), $this->packages)),
            'components' => implode(' ', array_map(Arguments::rustupComponent(...), $this->components)),
        ]);
    }
}
