<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\CacheManager\PhpBaseImage;
use App\System\Project\Dind\LxcfsProc;

/**
 * What a compose file the engine wrote, and the account can rewrite, would reach that the hardening keeps away:
 * checked again right before compose creates containers from it. The binds the engine adds itself after hardening,
 * lxcfs's /proc files and the account's Composer cache, are the only host paths it allows beyond the policy.
 */
final class RunFileEscapes
{
    /**
     * @param  array<array-key, mixed>|null  $compose  the parsed file; null when it cannot be read
     * @param  array<string, list<?string>|string>  $env  what compose may interpolate with ({@see ComposeInterpolation})
     * @return list<string>
     */
    public static function in(?array $compose, array $env, string $accountUser, string $projectDir, string $composerCache): array
    {
        if ($compose === null) {
            return ['the file cannot be read'];
        }
        $escapes = array_key_exists('include', $compose) ? ['include'] : [];
        [$compose] = CheckoutBindVolumes::asServiceBinds($compose);
        [, $fileSources] = ServiceHardener::withoutUnsafeFileSources($compose, $env, $accountUser, $projectDir);
        [, $driverOptions] = ServiceHardener::withoutVolumeDriverOptions($compose, $env);
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            foreach (ServiceHardener::escapesIn(self::withoutEngineBinds($service, $composerCache), $env, $accountUser, $projectDir) as $escape) {
                $escapes[] = "{$name}: {$escape}";
            }
        }

        return [...$escapes, ...$fileSources, ...$driverOptions];
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withoutEngineBinds(array $service, string $composerCache): array
    {
        if (! is_array($service['volumes'] ?? null)) {
            return $service;
        }
        $service['volumes'] = array_values(array_filter(
            $service['volumes'],
            static fn (mixed $volume): bool => ! self::isEngineBind($volume, $composerCache)
        ));

        return $service;
    }

    private static function isEngineBind(mixed $volume, string $composerCache): bool
    {
        [$source, $target] = self::sourceAndTarget($volume);
        if ($source === null || $target === null) {
            return false;
        }
        if ($source === $composerCache && $target === PhpBaseImage::COMPOSER_CACHE_DIR) {
            return true;
        }
        $file = basename($source);

        return $source === LxcfsProc::PROC_DIR.'/'.$file && $target === '/proc/'.$file && preg_match('/^[a-z]+$/', $file) === 1;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private static function sourceAndTarget(mixed $volume): array
    {
        if (is_string($volume)) {
            $parts = explode(':', $volume);

            return count($parts) >= 2 ? [$parts[0], $parts[1]] : [null, null];
        }
        if (is_array($volume) && ($volume['type'] ?? 'bind') === 'bind') {
            return [
                is_string($volume['source'] ?? null) ? $volume['source'] : null,
                is_string($volume['target'] ?? null) ? $volume['target'] : null,
            ];
        }

        return [null, null];
    }
}
