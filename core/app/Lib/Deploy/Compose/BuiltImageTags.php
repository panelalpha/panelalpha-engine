<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\CacheManager\ImageTransfer;

/**
 * A service that builds names its image only to tag the build. ethlance's `image: ${DOCKER_REGISTRY}/ethlance-server:latest`
 * and scratchpads2's `image: naturalhistorymuseum/scratchpads.varnish:${TAG}`, with the variable unset, resolve to
 * `/ethlance-server:latest` and `…varnish:`, which docker refuses as a tag ("invalid tag …: invalid reference format")
 * after building nothing — although no registry is asked for that image at all.
 *
 * Such an `image:` becomes the tag the variable left incomplete: an empty registry or path segment dropped, an empty
 * tag read as `latest`. Every service naming the same `image:` gets the same tag, so a service that runs a sibling's
 * build keeps finding it. When even that is not a reference (an empty name, a placeholder digest), the `image:` is
 * left out so Compose names each build itself — only when every service naming it builds, since a service that runs
 * the build by that name would have nothing to run.
 *
 * Only a value the engine can resolve for certain is changed ({@see ComposeImageRefs::judge()}); a service that only
 * runs an image is left to {@see ComposeImageRefs}, which refuses it with the variable to set.
 */
final class BuiltImageTags
{
    /**
     * @param  array<mixed>  $services
     * @param  array<string, list<?string>|string>  $env  as {@see ComposeInterpolation::candidates()} takes it
     * @return array{services: array<mixed>, retagged: list<array{services: list<string>, image: string, resolved: string, reason: string, tag: ?string}>}
     */
    public static function apply(array $services, array $env): array
    {
        [$named, $built] = self::byImage($services);

        $retagged = [];
        foreach (array_keys($built) as $declared) {
            $declared = (string) $declared;
            $judged = ComposeImageRefs::judge($declared, $env);
            if ($judged === null) {
                continue;
            }
            $tag = self::repaired($judged['resolved']);
            if ($tag === null && count($built[$declared]) !== count($named[$declared])) {
                continue;
            }
            foreach ($named[$declared] as $name) {
                if ($tag === null) {
                    unset($services[$name]['image']);
                } else {
                    $services[$name]['image'] = $tag;
                }
            }
            $retagged[] = ['services' => array_map('strval', $named[$declared]), 'image' => $declared, 'tag' => $tag] + $judged;
        }

        return ['services' => $services, 'retagged' => $retagged];
    }

    /**
     * The log line for one `image:` changed.
     *
     * @param  array{services: list<string>, image: string, resolved: string, reason: string, tag: ?string}  $retagged
     */
    public static function line(array $retagged): string
    {
        $who = count($retagged['services']) === 1
            ? 'Service '.$retagged['services'][0].' names its image'
            : 'Services '.implode(', ', $retagged['services']).' name their image';
        $then = $retagged['tag'] === null
            ? 'so the image name is left out and Compose names the build itself'
            : 'so the build is tagged '.$retagged['tag'].' instead';

        return "{$who} {$retagged['image']}, which resolves to \"{$retagged['resolved']}\" ({$retagged['reason']}) "
            ."and Docker cannot use as a tag; the image is built here, not pulled, {$then}";
    }

    /**
     * Every trimmed `image:` value, with the services naming it and those of them that build.
     *
     * @param  array<mixed>  $services
     * @return array{0: array<string, list<int|string>>, 1: array<string, list<int|string>>}
     */
    private static function byImage(array $services): array
    {
        $named = [];
        $built = [];
        foreach ($services as $name => $service) {
            if (! is_array($service) || ! is_string($service['image'] ?? null) || trim($service['image']) === '') {
                continue;
            }
            $image = trim($service['image']);
            $named[$image][] = $name;
            if (isset($service['build'])) {
                $built[$image][] = $name;
            }
        }

        return [$named, $built];
    }

    /**
     * The reference an empty variable broke, made whole: `/app:latest` → `app:latest`, `ghcr.io//app:` →
     * `ghcr.io/app:latest`. Null when that still is not a reference docker accepts, or carries a digest a build cannot
     * produce.
     */
    private static function repaired(string $resolved): ?string
    {
        if (str_contains($resolved, '@')) {
            return null;
        }
        $tag = trim((string) preg_replace('#/{2,}#', '/', $resolved), '/');
        if (str_ends_with($tag, ':')) {
            $tag .= 'latest';
        }
        $normalized = str_contains(basename($tag), ':') ? $tag : $tag.':latest';

        return ImageTransfer::isSafeImageRef($normalized) ? $tag : null;
    }
}
