<?php

namespace App\System\Project;

/**
 * What a push into a classic home needs once its process is gone: rollback state, then the target's addresses once its
 * site is replaced. A push that ends removes it, so one left behind stopped without finishing or rolling back.
 */
final class PushJournal
{
    public static function pathFor(string $rollbackDir): string
    {
        return rtrim($rollbackDir, '/').'.push.json';
    }

    /** @param array<string, mixed> $state */
    public static function write(string $path, array $state): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Failed to prepare '{$dir}' for the push journal.");
        }
        $temp = $path.'.tmp';
        if (file_put_contents($temp, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false
            || ! chmod($temp, 0600) || ! rename($temp, $path)) {
            @unlink($temp);
            throw new \RuntimeException("Failed to write the push journal '{$path}'.");
        }
    }

    /** @return array<string, mixed>|null */
    public static function read(string $path): ?array
    {
        if (! is_file($path) || is_link($path)) {
            return null;
        }
        $state = json_decode((string) file_get_contents($path), true);

        return is_array($state) ? $state : null;
    }

    public static function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
