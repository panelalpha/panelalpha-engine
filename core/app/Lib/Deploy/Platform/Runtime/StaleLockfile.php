<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\System\Privileged\BuildCommands;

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

    /**
     * $install installing from package.json instead of its lockfile, or null when it is not one frozen install; the
     * host build keeps the lockfiles the install rewrites ({@see BuildCommands::withKeptLockfiles()}).
     */
    public static function unfrozen(string $install): ?string
    {
        [$prefix, $command] = HostBuildCommands::jsCommand(trim($install));
        if (preg_match('/\s&&\s/', $command) === 1) {
            return null;
        }
        $body = HostNodeBuild::stripLeadingEnvAssignments($command);
        $unfrozen = $body;
        foreach (self::UNFROZEN as $pattern => $replacement) {
            $unfrozen = (string) preg_replace($pattern, $replacement, $unfrozen, 1);
        }
        if ($unfrozen === $body || str_contains($unfrozen, "'")) {
            return null;
        }

        return $prefix.substr($command, 0, strlen($command) - strlen($body)).$unfrozen;
    }
}
