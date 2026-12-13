<?php

namespace App\System\Project\Backup;

use RuntimeException;

/**
 * What a downloaded backup item takes once it is unpacked. A backup item records its gzip size, and a home of text
 * and PHP unpacks to two or three times that, so a disk limit can only be held against what the gzip stream really
 * holds. A file that is not gzip counts as it is.
 */
final class UnpackedSize
{
    private const int CHUNK = 1024 * 1024;

    /** The bytes $path unpacks to, read no further than one chunk past $atMost so an oversized item is not read whole. */
    public static function of(string $path, int $atMost = PHP_INT_MAX): int
    {
        $stream = @gzopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException("{$path} could not be read to measure what it unpacks to.");
        }

        $total = 0;
        try {
            while ($total <= $atMost && ! gzeof($stream)) {
                $chunk = gzread($stream, self::CHUNK);
                if ($chunk === false) {
                    throw new RuntimeException("{$path} could not be read to measure what it unpacks to.");
                }
                if ($chunk === '') {
                    break;
                }
                $total += strlen($chunk);
            }
        } finally {
            gzclose($stream);
        }

        return $total;
    }
}
