<?php

namespace App\System\Project\Backup;

use RuntimeException;

/**
 * How many inodes a downloaded backup item takes once it is unpacked: the files, folders and links in its tar stream,
 * gzipped or not. Hard links share their target's inode; pax, long-name and volume headers describe the next entry or
 * the archive, not a file of their own.
 */
final class TarEntries
{
    private const int BLOCK = 512;

    private const int CHUNK = 1024 * 1024;

    /** Typeflags that make no inode of their own. */
    private const array NO_INODE = ['1', 'x', 'g', 'L', 'K', 'V'];

    /** The entries in $path, read no further than the entry past $atMost so an oversized item is not read whole. */
    public static function count(string $path, int $atMost = PHP_INT_MAX): int
    {
        $stream = @gzopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException("{$path} could not be read to count the files it unpacks to.");
        }

        $entries = 0;
        $buffer = '';
        $skip = 0;
        try {
            while ($entries <= $atMost) {
                if (strlen($buffer) < self::BLOCK) {
                    if (gzeof($stream)) {
                        break;
                    }
                    $chunk = gzread($stream, self::CHUNK);
                    if ($chunk === false) {
                        throw new RuntimeException("{$path} could not be read to count the files it unpacks to.");
                    }
                    if ($chunk === '') {
                        break;
                    }
                    $buffer .= $chunk;

                    continue;
                }
                if ($skip > 0) {
                    $dropped = min($skip, strlen($buffer) - strlen($buffer) % self::BLOCK);
                    $buffer = substr($buffer, $dropped);
                    $skip -= $dropped;

                    continue;
                }
                $header = substr($buffer, 0, self::BLOCK);
                $buffer = substr($buffer, self::BLOCK);
                if (trim($header, "\0") === '') {
                    break;
                }
                if (! in_array($header[156], self::NO_INODE, true)) {
                    $entries++;
                }
                $skip = intdiv(self::size(substr($header, 124, 12)) + self::BLOCK - 1, self::BLOCK) * self::BLOCK;
            }
        } finally {
            gzclose($stream);
        }

        return $entries;
    }

    /** The data size a header names: octal digits, or GNU's base-256 when the first byte has its high bit set. */
    private static function size(string $field): int
    {
        if ((ord($field[0]) & 0x80) !== 0) {
            $size = ord($field[0]) & 0x7F;
            for ($i = 1; $i < strlen($field); $i++) {
                $size = ($size << 8) | ord($field[$i]);
            }

            return $size;
        }

        return (int) octdec(trim($field, " \0"));
    }
}
