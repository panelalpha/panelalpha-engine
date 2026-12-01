<?php

namespace App\Lib\Deploy\Env;

/**
 * The names a repository gives the `.env` template it expects copied (`.env.example`, `.env.sample`,
 * `.example.env`, `.sample.env`); one list, so seeding `.env` and the inspect report agree.
 */
final class EnvTemplates
{
    /** @var list<string> in order of preference */
    public const NAMES = [
        '.env.example',
        '.env.sample',
        '.env.template',
        '.example.env',
        '.sample.env',
        'example.env',
        '.env.dist',
    ];

    /**
     * The first template present.
     *
     * @param  callable(string): bool  $exists  name => whether that file exists
     */
    public static function first(callable $exists): ?string
    {
        foreach (self::NAMES as $name) {
            if ($exists($name)) {
                return $name;
            }
        }

        return null;
    }

    public static function isTemplate(string $path): bool
    {
        return in_array(basename($path), self::NAMES, true);
    }

    /**
     * A template for one way of running the app, not for `.env` itself: `.env.selfhost.example` beside
     * `.env.cloud.example` (Ignidash), `.env.docker.example`. `.env.local.example` is not one of these:
     * it has a destination of its own.
     */
    public static function isVariant(string $path): bool
    {
        $name = basename($path);
        if (self::isTemplate($name) || preg_match('/^\.env\.local\.(?:example|sample|template|dist)$/', $name) === 1) {
            return false;
        }

        return preg_match('/^\.env\.[A-Za-z0-9_][A-Za-z0-9_.-]*\.(?:example|sample|template|dist)$/', $name) === 1;
    }
}
