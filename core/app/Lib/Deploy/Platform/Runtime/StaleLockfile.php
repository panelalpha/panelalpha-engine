<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\System\Privileged\BuildStep;

/**
 * A lockfile the frozen install refused because it no longer matches package.json, and the same install without
 * the freeze: the dependencies the project declares are the ones it builds with, as a plain `npm install` would.
 * The checkout keeps its own lockfile; only node_modules holds what the unfrozen install resolved.
 */
final class StaleLockfile
{
    /**
     * What npm ci, pnpm, Yarn 1 and Yarn Berry print when the lockfile disagrees with package.json.
     *
     * @var list<string>
     */
    private const REFUSALS = [
        '/can only install packages when your package\.json and package-lock\.json(?: or npm-shrinkwrap\.json)? are in sync/i',
        '/ERR_PNPM_OUTDATED_LOCKFILE/',
        '/ERR_PNPM_LOCKFILE_CONFIG_MISMATCH/',
        '/Your lockfile needs to be updated, but yarn was run with `--frozen-lockfile`/i',
        '/YN0028\b/',
    ];

    /**
     * Each frozen spelling and its unfrozen one; pnpm and Berry freeze by default under CI=1, so they are told not to.
     *
     * @var array<string, string>
     */
    private const UNFROZEN = [
        '/^npm ci\b/' => 'npm install',
        '/^(pnpm install\b.*?)\s--frozen-lockfile\b/' => '$1 --no-frozen-lockfile',
        '/^(yarn install\b.*?)\s--frozen-lockfile\b/' => '$1',
        '/^(yarn install\b.*?)\s--immutable\b/' => '$1 --no-immutable',
    ];

    public static function refusedBy(string $failure): bool
    {
        foreach (self::REFUSALS as $pattern) {
            if (preg_match($pattern, $failure) === 1) {
                return true;
            }
        }

        return false;
    }

    /** $install with each frozen step installing from package.json, or null when no step is frozen. */
    public static function unfrozen(string $install): ?string
    {
        [$prefix, $segments] = self::segments($install);
        $changed = false;
        foreach ($segments as $i => $segment) {
            $unfrozen = self::unfrozenSegment($segment);
            if ($unfrozen !== null) {
                $segments[$i] = $unfrozen;
                $changed = true;
            }
        }

        return $changed ? $prefix.implode(' && ', $segments) : null;
    }

    /**
     * The steps of {@see unfrozen()} that the host build runs keeping the checkout's lockfiles, by their text: each
     * frozen step of $install, unfrozen.
     *
     * @return array<string, BuildStep>
     */
    public static function keptSteps(string $install): array
    {
        $steps = [];
        foreach (self::segments($install)[1] as $segment) {
            $unfrozen = self::unfrozenSegment($segment);
            if ($unfrozen !== null) {
                $steps[$unfrozen] = BuildStep::keepingLockfiles($unfrozen);
            }
        }

        return $steps;
    }

    /**
     * What the engine put in front of $install, and the `&&` steps after it.
     *
     * @return array{string, list<string>}
     */
    private static function segments(string $install): array
    {
        [$prefix, $command] = HostBuildCommands::jsCommand(trim($install));

        return [$prefix, preg_split('/\s+&&\s+/', $command) ?: []];
    }

    /** One `&&` step, keeping its leading `KEY=value` env, or null when it is not a frozen install. */
    private static function unfrozenSegment(string $segment): ?string
    {
        $command = HostNodeBuild::stripLeadingEnvAssignments($segment);
        $env = substr(trim($segment), 0, strlen(trim($segment)) - strlen($command));
        $unfrozen = $command;
        foreach (self::UNFROZEN as $pattern => $replacement) {
            $unfrozen = (string) preg_replace($pattern, $replacement, $unfrozen, 1);
        }
        if ($unfrozen === $command || str_contains($unfrozen, "'")) {
            return null;
        }

        return $env.$unfrozen;
    }
}
