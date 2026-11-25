<?php

namespace App\System\Project\Dind\Strategy;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;

/** What {@see FrameworkStrategy} writes a host build's serving side from, kept from the prepare until the build has run. */
final class HostBuiltServing
{
    /**
     * @param  array<string, mixed>  $decision  the detected decision, with the runtime image
     * @param  array<string, mixed>  $stack  the decision the compose is rendered from, sidecars, database and env layered in
     */
    public function __construct(
        public readonly array $decision,
        public readonly array $stack,
        public readonly string $projectDir,
        public readonly ?string $chown,
        public readonly int $port,
        public readonly ?AppConfig $appConfig,
    ) {}
}
