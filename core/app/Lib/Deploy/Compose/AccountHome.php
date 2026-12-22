<?php

namespace App\Lib\Deploy\Compose;

/**
 * The paths a checkout's home goes by in the account container. A push stages the tree it will put in place under
 * `~/.incoming`: what that tree names in the account's home is the copy beside it once the push swaps it in, so a
 * staged checkout answers to both its own path and the live one.
 */
final class AccountHome
{
    private const HOMES = '/home';

    private const STAGED = '.incoming';

    /** @return list<string> the longest first */
    public static function pathsFor(string $projectDir): array
    {
        $home = dirname(rtrim($projectDir, '/'));
        if (basename($home) !== self::STAGED) {
            return [self::HOMES.'/'.basename($home)];
        }
        $live = self::HOMES.'/'.basename(dirname($home));

        return [$live.'/'.self::STAGED, $live];
    }
}
