<?php

namespace App\System\Project\PhpHosting;

/** Where the PHP hosting project a copy's files came from served its site, and where it recorded its WordPress. */
final readonly class CopiedSite
{
    public function __construct(
        public string $domain,
        public string $documentRoot,
        public string $home,
        public ?string $installPath,
    ) {}
}
