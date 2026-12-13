<?php

namespace App\System\Privileged;

final class BuildContainer
{
    /**
     * @param  array<string, string>  $mounts  container path => path in the account's container
     * @param  array<string, string>  $environment  name => value
     */
    public function __construct(
        public readonly string $memory,
        public readonly array $mounts,
        public readonly string $workdir,
        public readonly array $environment,
        public readonly string $image,
    ) {}
}
