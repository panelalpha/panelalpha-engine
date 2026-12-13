<?php

namespace App\Lib\Deploy\Compose;

/**
 * A service behind a `profiles:` nothing enables is not in the project Compose builds, so Compose refuses the whole
 * file when a service that does start depends on it ("depends on undefined service"). kubeflow/hub keeps `mysql`
 * behind a profile and starts `model-registry`, which depends on it. Such a dependency loses its `profiles:`.
 */
final class GatedDependencies
{
    /** The keys whose strings may name another service. */
    private const REFERENCE_KEYS = ['depends_on', 'links', 'volumes_from', 'network_mode'];

    /**
     * @param  array<string, mixed>  $compose
     * @param  array<string, list<?string>|string>  $env  what Compose may interpolate with
     * @return array{compose: array<string, mixed>, started: list<string>}
     */
    public static function started(array $compose, array $env): array
    {
        $env = self::settled($env);
        $active = array_map('trim', explode(',', $env['COMPOSE_PROFILES'] ?? ''));
        $started = [];
        while (($name = self::nextGated($compose['services'], $active, $env)) !== null) {
            unset($compose['services'][$name]['profiles']);
            $started[] = $name;
        }

        return ['compose' => $compose, 'started' => $started];
    }

    /**
     * The one value each variable ends up with: the account's own comes last and wins.
     *
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, string>
     */
    private static function settled(array $env): array
    {
        $settled = [];
        foreach ($env as $name => $states) {
            foreach ((array) $states as $value) {
                $settled[$name] = $value ?? $settled[$name] ?? null;
            }
        }

        return array_filter($settled, is_string(...));
    }

    /**
     * @param  array<array-key, mixed>  $services
     * @param  list<string>  $active
     * @param  array<string, string>  $env
     */
    private static function nextGated(array $services, array $active, array $env): ?string
    {
        foreach ($services as $service) {
            if (! is_array($service) || self::isGated($service, $active)) {
                continue;
            }
            foreach (self::requiredBy($service, $env) as $name) {
                if (is_array($services[$name] ?? null) && self::isGated($services[$name], $active)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  list<string>  $active
     */
    private static function isGated(array $service, array $active): bool
    {
        $profiles = $service['profiles'] ?? null;

        return is_array($profiles) && $profiles !== [] && array_intersect($profiles, $active) === [];
    }

    /**
     * The services Compose refuses to start $service without; `required: false` is not one of them.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, string>  $env
     * @return list<string>
     */
    private static function requiredBy(array $service, array $env): array
    {
        $references = array_intersect_key($service, array_flip(self::REFERENCE_KEYS));
        array_walk_recursive($references, static function (mixed &$value) use ($env): void {
            $value = is_string($value) ? ComposeInterpolation::candidates($value, $env)[0] ?? $value : $value;
        });
        if (is_array($references['depends_on'] ?? null)) {
            $references['depends_on'] = array_filter(
                $references['depends_on'],
                static fn (mixed $condition): bool => ! is_array($condition) || ($condition['required'] ?? true) !== false
            );
        }

        return ServiceDependencies::namesIn($references);
    }
}
