<?php

namespace App\System\Project\Backup;

/** A gzipped SQL dump, read for whether WordPress's tables are in it. */
final class WordPressDump
{
    private const CHUNK_BYTES = 65536;

    private const OPTIONS_TABLE = '/^CREATE TABLE (?:IF NOT EXISTS )?`[^`]*options`/';

    public function __construct(private readonly string $path) {}

    public function isOne(): bool
    {
        $stream = @gzopen($this->path, 'rb');
        if ($stream === false) {
            return false;
        }
        try {
            while (($line = gzgets($stream, self::CHUNK_BYTES)) !== false) {
                if (preg_match(self::OPTIONS_TABLE, $line) === 1) {
                    return true;
                }
            }

            return false;
        } finally {
            gzclose($stream);
        }
    }
}
