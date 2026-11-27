<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Template\Template;
use App\Lib\Deploy\Template\TemplateException;

/**
 * The root broker's recipes (`dockerfiles/root-broker/recipes/`): it renders them to build our host images, and core
 * renders the same files only to name and verify what it builds. Read where the broker's directory is mounted, else
 * from the checkout.
 */
final class RecipeFiles
{
    private const MOUNTED = '/usr/local/lib/panelalpha/recipes';

    private const IN_CHECKOUT = '/../../../../../dockerfiles/root-broker/recipes';

    /** @var array<string, string> */
    private static array $cache = [];

    public static function template(string $name): Template
    {
        return Template::fromString(self::contents($name));
    }

    public static function contents(string $name): string
    {
        return self::$cache[$name] ??= self::read(self::directory().'/'.$name);
    }

    public static function directory(): string
    {
        if (is_dir(self::MOUNTED)) {
            return self::MOUNTED;
        }
        $path = __DIR__.self::IN_CHECKOUT;

        return realpath($path) ?: $path;
    }

    private static function read(string $path): string
    {
        $contents = is_file($path) ? @file_get_contents($path) : false;
        if (! is_string($contents)) {
            throw TemplateException::missingFile($path);
        }

        return $contents;
    }
}
