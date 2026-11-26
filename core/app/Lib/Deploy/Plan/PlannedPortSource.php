<?php

namespace App\Lib\Deploy\Plan;

use App\Lib\Deploy\Platform\PlatformRegistry;
use App\Lib\Deploy\Platform\Strategies;

/**
 * Where a plan's port came from, in words: monitoring replaces the digits of a signature, so `3000 → 5173` and
 * `8080 → 3000` would group as one correction where the guess that was wrong differs.
 */
final class PlannedPortSource
{
    /** The recipe's own `port:`, or the repository's Dockerfile. */
    public const DECLARED = 'declared';

    /** The port the repository's compose file publishes. */
    public const DETECTED = 'detected';

    /** Nothing names one: the engine's default for what serves the project. */
    public const DEFAULT = 'recipe-default';

    /** Where the application turned out to listen instead. */
    public const MOVED = 'other';

    public static function of(DeploySpec $planned): string
    {
        if (self::recipeDeclares($planned)) {
            return self::DECLARED;
        }

        return match ($planned->strategy) {
            Strategies::COMPOSE => self::DETECTED,
            Strategies::DOCKERFILE => self::DECLARED,
            default => self::DEFAULT,
        };
    }

    private static function recipeDeclares(DeploySpec $planned): bool
    {
        if ($planned->recipe === null || $planned->port === null) {
            return false;
        }
        try {
            return PlatformRegistry::find($planned->recipe)?->port === $planned->port;
        } catch (\Throwable) {
            return false;
        }
    }
}
