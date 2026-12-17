<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\CacheManager\ImageTransfer;

/**
 * The `image:` values `docker compose up` cannot use at all: `sio2project/oioioi:$OIOIOI_VERSION` with the
 * variable unset is `sio2project/oioioi:`, whose tag is empty, and `ghcr.io/an/app@sha256:replace-with-…`
 * carries a placeholder where a digest belongs. Docker answers "invalid reference format", naming neither the
 * service nor the variable, so the deploy log says nothing a user can act on.
 *
 * Only a reference the engine can resolve for certain is judged: an unreadable interpolation, `${VAR:?}` (compose
 * itself refuses it with the variable's own message) or a variable the account container sets are left to compose.
 */
final class ComposeImageRefs
{
    /** `$NAME`, `${NAME}`, `${NAME:-default}`, `${…}` nested: only the name is read here. */
    private const VARIABLE = '/\$\{?([A-Za-z_][A-Za-z0-9_]*)/';

    /**
     * One entry per service whose `image:` docker would refuse.
     *
     * @param  array<string, list<?string>|string>  $env  as {@see ComposeInterpolation::candidates()} takes it
     * @param  list<string>  $activeProfiles  COMPOSE_PROFILES; a service behind any other profile never starts
     * @return list<array{service: string, image: string, resolved: string, reason: string}>
     */
    public static function unusable(string $composeYaml, array $env, array $activeProfiles = []): array
    {
        $compose = ComposeYaml::parse($composeYaml);
        if (! is_array($compose) || ! is_array($compose['services'] ?? null)) {
            return [];
        }

        $unusable = [];
        foreach ($compose['services'] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            $declared = $service['image'] ?? null;
            // No `image:` is fine: compose names a built image itself.
            if (! is_string($declared) || trim($declared) === '' || ! DeployCompose::isActive($service, $activeProfiles)) {
                continue;
            }

            $judged = self::judge(trim($declared), $env);
            if ($judged === null) {
                continue;
            }

            $unusable[] = ['service' => (string) $name, 'image' => trim($declared)] + $judged;
        }

        return $unusable;
    }

    /**
     * One `image:` value as compose runs it, when docker would refuse it; null when it is usable or the engine cannot
     * tell ({@see resolved()}).
     *
     * @param  array<string, list<?string>|string>  $env  as {@see ComposeInterpolation::candidates()} takes it
     * @return array{resolved: string, reason: string}|null
     */
    public static function judge(string $declared, array $env): ?array
    {
        $resolved = self::resolved($declared, $env);
        if ($resolved === null || ImageTransfer::isSafeImageRef(self::normalized($resolved))) {
            return null;
        }

        return ['resolved' => $resolved, 'reason' => self::reason($resolved, $declared, $env)];
    }

    /**
     * What the deploy fails with, instead of the daemon's words: which service, which reference, and the variable
     * that left it unusable.
     *
     * @param  list<array{service: string, image: string, resolved: string, reason: string}>  $unusable
     */
    public static function message(array $unusable): string
    {
        $lines = [];
        foreach ($unusable as $entry) {
            $resolved = $entry['resolved'] === $entry['image'] ? '' : ' resolves to "'.$entry['resolved'].'"';
            $lines[] = "- service \"{$entry['service']}\": \"{$entry['image']}\"{$resolved}; {$entry['reason']}.";
        }

        $lead = count($lines) === 1
            ? 'The compose file names an image Docker cannot use, so the app did not start:'
            : 'The compose file names '.count($lines).' images Docker cannot use, so the app did not start:';

        return $lead."\n".implode("\n", $lines)."\n"
            .'Docker refuses such a reference as "invalid reference format". Set the value, or give the image a '
            .'complete name (a repository and a tag or a digest), and deploy again.';
    }

    /**
     * The reference as compose runs it, or null when the engine cannot tell (an unresolved `$`, two possible
     * values, `${VAR:?}` with the variable unset — compose's own message is better there).
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function resolved(string $image, array $env): ?string
    {
        if (! str_contains($image, '$')) {
            return $image;
        }
        $candidates = ComposeInterpolation::candidates($image, $env);
        if ($candidates === null || count($candidates) !== 1) {
            return null;
        }

        return trim((string) $candidates[0]);
    }

    /** As docker records it, so an untagged `name` is not read as an empty tag. */
    private static function normalized(string $resolved): string
    {
        if ($resolved === '' || str_contains($resolved, '@') || str_contains(basename($resolved), ':')) {
            return $resolved;
        }

        return $resolved.':latest';
    }

    /**
     * @param  array<string, list<?string>|string>  $env
     */
    private static function reason(string $resolved, string $declared, array $env): string
    {
        $at = strpos($resolved, '@');
        if ($at !== false) {
            $digest = substr($resolved, $at + 1);

            return preg_match('/^sha256:[a-f0-9]{64}$/i', $digest) === 1
                ? 'its name is empty'
                : "its digest is \"{$digest}\", which is not a sha256 digest of 64 hex characters";
        }
        if ($resolved === '') {
            return 'it is empty';
        }
        if (str_ends_with($resolved, ':')) {
            return self::because('its tag is empty', $declared, $env);
        }
        if (str_starts_with($resolved, '/') || str_contains($resolved, '//')) {
            return self::because('a part of its name before a "/" is empty', $declared, $env);
        }

        return 'it is not a Docker image reference';
    }

    /**
     * @param  array<string, list<?string>|string>  $env
     */
    private static function because(string $what, string $declared, array $env): string
    {
        $empty = self::emptyVariables($declared, $env);

        return $empty === [] ? $what : $what.' because '.self::names($empty).' not set in the project\'s environment';
    }

    /**
     * The variables the value names that have no value anywhere: those are what left the reference incomplete.
     *
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    private static function emptyVariables(string $declared, array $env): array
    {
        preg_match_all(self::VARIABLE, $declared, $matches);
        $names = array_values(array_unique($matches[1]));

        return array_values(array_filter($names, static function (string $name) use ($env): bool {
            $states = $env[$name] ?? null;
            if ($states === null) {
                return true;
            }
            foreach ((array) $states as $state) {
                if (is_string($state) && $state !== '') {
                    return false;
                }
            }

            return true;
        }));
    }

    /** @param  list<string>  $names */
    private static function names(array $names): string
    {
        if (count($names) === 1) {
            return $names[0].' is';
        }
        $last = array_pop($names);

        return implode(', ', $names).' and '.$last.' are';
    }
}
