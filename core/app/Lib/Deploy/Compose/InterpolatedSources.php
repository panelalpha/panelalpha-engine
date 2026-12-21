<?php

namespace App\Lib\Deploy\Compose;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * What a hardened compose file reaches through its variables alone. A deploy checks every value they may take
 * then; a variable set afterwards reaches the file with no deploy in between, so its new value is checked here.
 */
final class InterpolatedSources
{
    /**
     * The mounts, env files, build sources, volume options and secret or config files that name a variable
     * and would resolve, with these values, to something the hardening refuses.
     *
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    public static function refusedIn(string $raw, array $env, string $accountUser, string $projectDir): array
    {
        $compose = self::parsed($raw);
        if ($compose === null) {
            return [];
        }
        [, $volumes] = ServiceHardener::withoutVolumeDriverOptions(['volumes' => self::interpolated($compose['volumes'] ?? null)], $env);
        [, $files] = ServiceHardener::withoutUnsafeFileSources([
            'secrets' => self::interpolated($compose['secrets'] ?? null),
            'configs' => self::interpolated($compose['configs'] ?? null),
        ], $env, $accountUser, $projectDir);

        return [...self::refusedInServices($compose, $env, $accountUser, $projectDir), ...$volumes, ...$files];
    }

    /**
     * @param  array<array-key, mixed>  $compose
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    private static function refusedInServices(array $compose, array $env, string $accountUser, string $projectDir): array
    {
        $refused = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            $sources = self::interpolatedSourcesOf($service);
            $forbidden = [
                ...ServiceHardener::forbiddenMounts($sources, $env, $accountUser, $projectDir),
                ...ServiceHardener::forbiddenEnvFiles($sources, $env, $accountUser, $projectDir),
                ...ServiceHardener::forbiddenBuildSources($sources, $env, $accountUser, $projectDir),
            ];
            foreach ($forbidden as $what) {
                $refused[] = "{$name}: {$what}";
            }
        }

        return $refused;
    }

    /**
     * @param  array<array-key, mixed>  $service
     * @return array<string, mixed>
     */
    private static function interpolatedSourcesOf(array $service): array
    {
        $envFiles = $service['env_file'] ?? null;
        $sources = [
            'volumes' => self::interpolated($service['volumes'] ?? null),
            'env_file' => self::interpolated(is_string($envFiles) ? [$envFiles] : $envFiles),
        ];
        if (self::isInterpolated($service['build'] ?? null)) {
            $sources['build'] = $service['build'];
        }

        return $sources;
    }

    /** @return array<array-key, mixed> */
    private static function interpolated(mixed $entries): array
    {
        return is_array($entries) ? array_filter($entries, self::isInterpolated(...)) : [];
    }

    private static function isInterpolated(mixed $value): bool
    {
        return $value !== null && str_contains((string) json_encode($value), '$');
    }

    /** @return array<array-key, mixed>|null */
    private static function parsed(string $raw): ?array
    {
        try {
            $parsed = self::untagged(Yaml::parse($raw, Yaml::PARSE_CUSTOM_TAGS));
        } catch (ParseException) {
            $parsed = ComposeYaml::parse($raw);
        }

        return is_array($parsed) ? $parsed : null;
    }

    private static function untagged(mixed $node): mixed
    {
        if ($node instanceof TaggedValue) {
            return self::untagged($node->getValue());
        }

        return is_array($node) ? array_map(self::untagged(...), $node) : $node;
    }
}
