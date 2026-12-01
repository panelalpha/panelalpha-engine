<?php

namespace App\Lib\Deploy\Compose;

/**
 * A `ports:` entry that names no port. `"${DATABASE_PORT}:${DATABASE_PORT}"` with nothing setting the variable
 * interpolates to `":"`, and compose refuses the whole file before anything starts: "no port specified: :<empty>".
 * The service publishes nothing instead, which is what port detection already concluded, and the deploy goes on.
 */
final class EmptyPortEntries
{
    /**
     * @param  array<string, mixed>  $compose
     * @param  array<string, list<?string>|string>  $env  what compose may interpolate with
     * @return array{compose: array<string, mixed>, dropped: list<string>}
     */
    public static function dropped(array $compose, array $env): array
    {
        $dropped = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            if (! is_array($service) || ! is_array($service['ports'] ?? null)) {
                continue;
            }
            $kept = [];
            foreach ($service['ports'] as $entry) {
                // The long syntax writes its target itself; only the short one can interpolate it away.
                if (! is_string($entry) || self::mayNameAPort($entry, $env)) {
                    $kept[] = $entry;

                    continue;
                }
                $dropped[] = "{$name} {$entry}";
            }
            if ($kept === []) {
                unset($compose['services'][$name]['ports']);

                continue;
            }
            $compose['services'][$name]['ports'] = $kept;
        }

        return ['compose' => $compose, 'dropped' => $dropped];
    }

    /**
     * Whether interpolation can give the entry a port at either end: null (unknowable) is left alone, so only
     * an entry that names no port under every value the project may set is dropped.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function mayNameAPort(string $entry, array $env): bool
    {
        $candidates = ComposeInterpolation::candidates($entry, $env);
        if ($candidates === null) {
            return true;
        }
        foreach ($candidates as $candidate) {
            if (! self::namesNoPort($candidate)) {
                return true;
            }
        }

        return false;
    }

    /** Docker reads the container side of a mapping from its last field; empty there is what it refuses. */
    private static function namesNoPort(string $entry): bool
    {
        $parts = explode(':', trim($entry));
        $container = (string) end($parts);

        return trim((string) preg_replace('#/.*$#', '', $container)) === '';
    }
}
