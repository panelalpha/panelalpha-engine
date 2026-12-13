<?php

namespace App\System\Services\Mysql;

/** What one database export produced: no credentials, only where the dump is and what it holds. */
final class DatabaseExportResult
{
    public function __construct(
        public readonly string $path,
        public readonly int $sizeBytes,
        public readonly string $sha256,
    ) {}

    /**
     * The block a finished task carries, so a client can fetch the file and check it.
     *
     * @return array{path: string, size_bytes: int, sha256: string}
     */
    public function details(): array
    {
        return [
            'path' => $this->path,
            'size_bytes' => $this->sizeBytes,
            'sha256' => $this->sha256,
        ];
    }
}
