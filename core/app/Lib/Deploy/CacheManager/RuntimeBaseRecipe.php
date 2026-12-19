<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Platform\Dockerfile\ArchivedDebianSources;
use App\Lib\Deploy\Template\Template;
use App\System\Privileged\Arguments;

/** The Dockerfile of a Ruby or Python {@see RuntimeBaseImage}. */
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
        return Template::named('dockerfile/'.$this->runtime.'-base')->render([
            $this->runtime.'_image' => Arguments::image($this->image),
            'packages' => implode(' ', array_map(Arguments::aptPackage(...), $this->packages)),
            'apt_archive' => ArchivedDebianSources::runLine($this->image),
        ]);
    }
}
