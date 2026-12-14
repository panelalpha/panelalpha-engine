<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * The newest Node a pnpm older than 8.3.1 runs on: on Node 20 and newer its bundled registry client fails every
 * request with ERR_INVALID_THIS, so the install dies before it reads a single package.
 */
final class PnpmNodeCeiling
{
    public const NODE_MAJOR = '18';

    private const FIRST_FIXED = '8.3.1';

    private const FIRST_FIXED_MAJOR = 8;

    /**
     * The ceiling as a constraint and where it came from, or null when the project does not install with such a pnpm.
     *
     * @param  array<string, mixed>  $package
     * @return array{0: string, 1: string}|null
     */
    public static function for(ProjectContext $context, array $package): ?array
    {
        if (JsPackageManager::detectPackageManager($context->files, $package) !== 'pnpm') {
            return null;
        }
        $pnpm = self::pnpmVersion($package, $context->projectDir === '' ? null : $context->projectDir);
        if (! self::failsOnNewNode($pnpm)) {
            return null;
        }

        return [self::NODE_MAJOR, 'pnpm '.$pnpm.' (fails on Node 20 and newer with ERR_INVALID_THIS)'];
    }

    /**
     * @param  array<string, mixed>  $package
     */
    private static function pnpmVersion(array $package, ?string $projectDir): string
    {
        $field = $package['packageManager'] ?? null;
        if (is_string($field) && preg_match('/^pnpm@(\d+(?:\.\d+){0,2})/', trim($field), $m) === 1) {
            return $m[1];
        }

        return (string) PnpmMajor::forProject($package, $projectDir);
    }

    /** A bare major installs that major's newest release, which for 8 is past {@see FIRST_FIXED}. */
    private static function failsOnNewNode(string $pnpm): bool
    {
        if (ctype_digit($pnpm)) {
            return (int) $pnpm < self::FIRST_FIXED_MAJOR;
        }

        return version_compare($pnpm, self::FIRST_FIXED, '<');
    }
}
