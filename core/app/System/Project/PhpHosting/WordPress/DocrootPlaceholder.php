<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Lib\Deploy\AccountHomeRead;
use App\System\Project\FileManager;
use Illuminate\Support\Facades\Log;

/**
 * The `index.html` a new domain's document root starts with (`<h1> domain </h1>`). Left beside a WordPress install, the
 * webserver's index order would still serve it for `/index.html`. Only that exact page goes; an `index.html` the
 * customer wrote stays.
 */
final class DocrootPlaceholder
{
    public const FILE = 'index.html';

    /** Longer than any placeholder: a domain is at most 253 characters. */
    private const READ_BYTES = 512;

    public static function isPlaceholder(string $contents): bool
    {
        return preg_match('~\A<h1> [a-z0-9.-]+ </h1>\s*\z~i', $contents) === 1;
    }

    public static function isAt(string $path): bool
    {
        $contents = AccountHomeRead::contents($path, self::READ_BYTES);

        return is_string($contents) && self::isPlaceholder($contents);
    }

    /**
     * Removes the placeholder from $dir, the absolute folder WordPress was put in, as the account $files acts for. A
     * failure is only logged: the install itself went through.
     *
     * @param  \Closure(): FileManager  $files  asked only when the placeholder is there
     */
    public static function removeFrom(string $dir, \Closure $files): bool
    {
        $index = rtrim($dir, '/').'/'.self::FILE;
        try {
            if (! self::isAt($index)) {
                return false;
            }
            $files()->remove($index);
        } catch (\Throwable $e) {
            Log::warning("The placeholder {$index} was left after WordPress was installed beside it: ".$e->getMessage());

            return false;
        }

        return true;
    }
}
