<?php

namespace App\Lib\Deploy\Platform\Runtime\Php;

/**
 * A committed composer.lock that no longer matches composer.json: `composer install` warns the lock is out of date
 * and then refuses the install ("Required package ... is not present in the lock file", or "... is in the lock file
 * as ... but that does not satisfy your constraint"). A lock written before a dependency was added or bumped is a
 * common state of a healthy repository, and composer.json is the dependency set the project declares.
 */
final class ComposerStaleLock
{
    /** What composer install prints when the lock it would install from is behind composer.json. */
    private const WARNING = '/Warning: The lock file is not up to date with the latest changes in composer\.json/i';

    /**
     * composer install's refusals for a lock that is behind the manifest.
     *
     * @var list<string>
     */
    private const REFUSALS = [
        '/Required package "([^"]+)" is not present in the lock file\./',
        '/Required package "([^"]+)" is in the lock file as "[^"]*" but that does not satisfy your constraint "[^"]*"\./',
    ];

    public static function refusedBy(string $failure): bool
    {
        if (preg_match(self::WARNING, $failure) !== 1) {
            return false;
        }
        foreach (self::REFUSALS as $pattern) {
            if (preg_match($pattern, $failure) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The packages composer.json requires that the lock file does not satisfy, in the order Composer named them.
     *
     * @return list<string>
     */
    public static function packages(string $failure): array
    {
        $names = [];
        foreach (self::REFUSALS as $pattern) {
            if (preg_match_all($pattern, $failure, $matches) > 0) {
                $names = [...$names, ...$matches[1]];
            }
        }

        return array_values(array_unique($names));
    }
}
