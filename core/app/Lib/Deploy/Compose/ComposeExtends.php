<?php

namespace App\Lib\Deploy\Compose;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * A service's `extends:` merged into it, so {@see ServiceHardener} reads the keys Compose would pull in;
 * `extends.file` is confined to the project root and rebased ({@see NestedCompose}). Own keys win.
 */
final class ComposeExtends
{
    private const MAX_DEPTH = 5;

    /**
     * The keys Compose overrides rather than merges in an `extends`: "command, entrypoint and healthcheck.test
     * are replaced". Appending them handed a service the extended one's command with its own command as trailing
     * arguments: `migrate` ran the production `migrate.js` the image does not carry instead of the override's
     * `bun run migrate`.
     */
    private const REPLACED = ['command', 'entrypoint', 'healthcheck.test'];

    /**
     * @param  array<string, mixed>  $compose  paths already relative to the project root
     * @param  callable(string): ?string  $read  project-relative path => contents, null when unreadable
     * @return array<string, mixed> the compose with every service's `extends` resolved and removed
     */
    public static function resolve(array $compose, callable $read): array
    {
        if (! is_array($compose['services'] ?? null)) {
            return $compose;
        }

        foreach ($compose['services'] as $name => $service) {
            if (is_array($service)) {
                $compose['services'][$name] = self::resolveService($service, $compose['services'], '', $read, [], 0);
            }
        }

        return $compose;
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<array-key, mixed>  $siblings  the service map `extends` (same-file) resolves against
     * @param  string  $siblingsFile  the project-relative file $siblings come from, '' for the project's own
     * @param  callable(string): ?string  $read
     * @param  list<string>  $seen  file:service keys already on the chain, to catch a cycle
     * @return array<string, mixed>
     */
    private static function resolveService(array $service, array $siblings, string $siblingsFile, callable $read, array $seen, int $depth): array
    {
        $extends = $service['extends'] ?? null;
        unset($service['extends']);
        if ($extends === null) {
            return $service;
        }
        if ($depth >= self::MAX_DEPTH) {
            throw new \InvalidArgumentException('The compose file nests extends: deeper than '.self::MAX_DEPTH.' levels.');
        }

        [$targetName, $file] = self::target($extends);
        if ($targetName === null) {
            return $service;
        }

        if ($file === null) {
            return self::extendSibling($service, $targetName, $siblings, $siblingsFile, $read, $seen, $depth);
        }

        return self::extendFromFile($service, $targetName, $file, $read, $seen, $depth);
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<array-key, mixed>  $siblings
     * @param  callable(string): ?string  $read
     * @param  list<string>  $seen
     * @return array<string, mixed>
     */
    private static function extendSibling(array $service, string $targetName, array $siblings, string $siblingsFile, callable $read, array $seen, int $depth): array
    {
        $key = $siblingsFile.':'.$targetName;
        if (in_array($key, $seen, true)) {
            throw new \InvalidArgumentException("The compose file extends {$targetName} in a cycle.");
        }
        if (! is_array($siblings[$targetName] ?? null)) {
            throw new \InvalidArgumentException("The compose file extends {$targetName}, which it does not define.");
        }
        $base = self::resolveService($siblings[$targetName], $siblings, $siblingsFile, $read, array_merge($seen, [$key]), $depth + 1);

        return self::merge($base, $service);
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  callable(string): ?string  $read
     * @param  list<string>  $seen
     * @return array<string, mixed>
     */
    private static function extendFromFile(array $service, string $targetName, string $file, callable $read, array $seen, int $depth): array
    {
        $relative = self::fromRoot($file);
        if (str_starts_with($relative, '/') || str_starts_with($relative, '..')) {
            throw new \InvalidArgumentException("The compose file extends {$file}, which is outside the project.");
        }
        $key = $relative.':'.$targetName;
        if (in_array($key, $seen, true)) {
            throw new \InvalidArgumentException("The compose file extends {$file} in a cycle.");
        }
        $raw = $read($relative);
        $parsed = $raw === null ? null : ComposeYaml::parse($raw);
        if (! is_array($parsed) || ! is_array($parsed['services'][$targetName] ?? null)) {
            throw new \InvalidArgumentException("The compose file extends {$targetName} from {$file}, which could not be read.");
        }
        $dir = dirname($relative) === '.' ? '' : dirname($relative);
        $rebased = NestedCompose::rebase(['services' => $parsed['services']], $dir)['services'];
        $base = self::resolveService($rebased[$targetName], $rebased, $relative, $read, array_merge($seen, [$key]), $depth + 1);

        return self::merge($base, $service);
    }

    /**
     * The extended service's name and the file it lives in (null = same file).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function target(mixed $extends): array
    {
        if (is_string($extends)) {
            return [trim($extends) === '' ? null : trim($extends), null];
        }
        if (! is_array($extends)) {
            return [null, null];
        }
        $service = is_string($extends['service'] ?? null) ? trim($extends['service']) : null;
        $file = is_string($extends['file'] ?? null) && trim($extends['file']) !== '' ? trim($extends['file']) : null;

        return [$service === '' ? null : $service, $file];
    }

    /**
     * Compose's `extends` merge: the extending service's keys win; lists are appended (base first) without
     * repeating an entry the base already lists, maps merged one level deeper the same way, so every escaping key
     * lands where the hardener sees it. `command`, `entrypoint` and `healthcheck.test` replace the base's value
     * instead of joining it, as Compose documents. A `!reset` or `!override` value takes the key's place instead of
     * merging into it. The same merge layers a service of a later `-f` file over the earlier one's.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $over
     * @param  string  $path  the key's path inside the service, for {@see self::REPLACED}
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $over, string $path = ''): array
    {
        foreach ($over as $key => $value) {
            $at = $path === '' ? (string) $key : $path.'.'.$key;
            if (self::isMergeTag($value)) {
                $base = self::replaced($base, $key, $value);

                continue;
            }
            if (! array_key_exists($key, $base)) {
                $base[$key] = $value;

                continue;
            }
            $existing = $base[$key];
            if (in_array($at, self::REPLACED, true)) {
                $base[$key] = $value;
            } elseif (is_array($existing) && is_array($value) && self::isList($existing) && self::isList($value)) {
                $base[$key] = self::appended($existing, $value);
            } elseif (is_array($existing) && is_array($value)) {
                $base[$key] = self::merge($existing, $value, $at);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * Compose's list merge: the base's entries first, then the extending service's ones it does not carry yet.
     * An entry listed by both means no more than one of it, and Compose refuses a sequence holding two identical
     * items: a service extending one that lists `networks: [studio-network]` and adding `[studio-network, app]`
     * failed the whole deploy with `services.api.networks items at 0 and 1 are equal`.
     *
     * @param  list<mixed>  $base
     * @param  list<mixed>  $over
     * @return list<mixed>
     */
    private static function appended(array $base, array $over): array
    {
        $merged = $base;
        foreach ($over as $entry) {
            if (! in_array($entry, $merged, true)) {
                $merged[] = $entry;
            }
        }

        return $merged;
    }

    private static function isMergeTag(mixed $value): bool
    {
        return $value instanceof TaggedValue
            && in_array($value->getTag(), [ComposeYaml::RESET_TAG, ComposeYaml::OVERRIDE_TAG], true);
    }

    /**
     * A `!reset null` removes the key, as Compose does; any other tagged value is the key's whole value.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private static function replaced(array $base, string|int $key, TaggedValue $value): array
    {
        if ($value->getTag() === ComposeYaml::RESET_TAG && $value->getValue() === null) {
            unset($base[$key]);

            return $base;
        }
        $base[$key] = $value->getValue();

        return $base;
    }

    /** @param array<array-key, mixed> $array */
    private static function isList(array $array): bool
    {
        return $array === [] || array_keys($array) === range(0, count($array) - 1);
    }

    /** `./docker/x.yml` -> `docker/x.yml`; `..`-leading when it leaves the project. */
    private static function fromRoot(string $path): string
    {
        $normalised = NestedCompose::path(trim($path), '');

        return $normalised === '.' ? '' : (string) preg_replace('#^\./#', '', $normalised);
    }
}
