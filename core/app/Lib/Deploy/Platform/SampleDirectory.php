<?php

namespace App\Lib\Deploy\Platform;

/**
 * Directories a repository keeps examples and tests in, never the application it deploys.
 */
final class SampleDirectory
{
    private const NAMES = ['e2e', 'test', 'tests', 'example', 'examples', 'sample', 'samples', 'demo', 'demos', 'fixtures', 'docs'];

    /** Whether any directory of a path relative to the checkout root is one of them. */
    public static function contains(string $relativeDir): bool
    {
        return array_intersect(array_map('strtolower', explode('/', trim($relativeDir, '/'))), self::NAMES) !== [];
    }
}
