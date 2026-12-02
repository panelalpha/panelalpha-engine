<?php

namespace App\Lib\Deploy\Registry;

/**
 * What a registry said about an image without pulling it: whether it is there for this host's platform, and the
 * ports and volumes its config declares.
 */
final class ImageLookup
{
    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    /** Refused even after logging in, or anonymously: a private image or one that does not exist (ghcr.io answers both alike). */
    public const DENIED = 'denied';

    /** Published, but not for this host's platform. */
    public const NO_PLATFORM = 'no_platform';

    /** Nothing could be asked: no answer, a refused address, a registry that is not a registry. */
    public const UNKNOWN = 'unknown';

    /**
     * @param  list<int>  $ports
     * @param  list<string>  $volumes
     */
    private function __construct(
        public readonly string $status,
        public readonly string $detail = '',
        public readonly array $ports = [],
        public readonly array $volumes = [],
    ) {}

    /**
     * @param  list<int>  $ports
     * @param  list<string>  $volumes
     */
    public static function found(array $ports, array $volumes): self
    {
        return new self(self::FOUND, '', $ports, $volumes);
    }

    public static function failed(string $status, string $detail = ''): self
    {
        return new self($status, $detail);
    }

    public function isFound(): bool
    {
        return $this->status === self::FOUND;
    }
}
