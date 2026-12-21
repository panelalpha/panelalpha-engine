<?php

namespace App\Lib\Deploy\Compose;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * A compose file layered over the engine's run file with `-f`, with its escapes removed and what it sets held to the
 * bounds the run file holds, as Compose's merge puts the override's value in place of the hardened one. A file with
 * nothing to remove or hold is returned byte for byte.
 */
final class ComposeOverride
{
    /**
     * A top-level volume redefined here applies to the base file's services too.
     *
     * @param  (callable(string): ?string)|null  $read  project-relative path => contents, for
     *                                                  the files it `include:`s; without one an include is refused
     * @param  array<string, list<?string>|string>  $env  what compose may interpolate the file with
     * @param  ?string  $accountUser  whose ~/.panelalpha a service may bind by its absolute path
     * @param  ?int  $accountMemoryMb  the account's memory, which a memory limit the override sets is held under
     * @param  list<string>|null  $defined  the services of the files under it: one the override adds, or replaces with
     *                                      `!override`, is hardened as the run file's are, defaults included; null
     *                                      when they are not known, and every service is only held to the bounds
     * @param  bool  $systemProject  a project the engine itself runs ({@see ServiceHardener::harden()})
     * @return array{yaml: ?string, removed: list<string>} yaml is null when
     *                                                     the file cannot be read, and so cannot be checked
     */
    public static function harden(
        string $raw,
        ?callable $read = null,
        array $env = [],
        ?string $accountUser = null,
        ?string $projectDir = null,
        ?int $accountMemoryMb = null,
        ?array $defined = null,
        bool $systemProject = false
    ): array {
        $parsed = self::parse($raw);
        if ($parsed === null) {
            return ['yaml' => null, 'removed' => []];
        }
        [$parsed, $sources] = self::withIncludesMerged($parsed, $read);
        [$parsed, $tags] = self::withBlocksUntagged($parsed);
        [$parsed, $rewritten] = CheckoutBindVolumes::asServiceBinds($parsed);
        [$parsed, $removed] = ServiceHardener::withoutVolumeDriverOptions($parsed, $env);
        [$parsed, $removed] = self::withServicesHardened($parsed, $removed, $env, $accountUser, $projectDir);
        [$parsed, $removed, $held] = self::withServicesBounded($parsed, $removed, $env, $accountUser, $projectDir, $tags, [
            'memory' => $accountMemoryMb,
            'defined' => $defined,
            'system' => $systemProject,
        ]);
        [$parsed, $files] = ServiceHardener::withoutUnsafeFileSources($parsed, $env, $accountUser, $projectDir);
        $removed = [...$removed, ...$files];
        $parsed = self::withBlocksRetagged($parsed, $tags);

        if ($sources !== null) {
            return ['yaml' => ComposeYaml::dump($parsed, $raw, 6, 2, ...$sources), 'removed' => $removed];
        }

        return $removed === [] && $rewritten === [] && ! $held
            ? ['yaml' => $raw, 'removed' => []]
            : ['yaml' => Yaml::dump($parsed, 6, 2), 'removed' => $removed];
    }

    /**
     * Compose layers an included file's services as written; merged in here, they get the override's checks.
     *
     * @param  array<string, mixed>  $parsed
     * @param  (callable(string): ?string)|null  $read
     * @return array{0: array<string, mixed>, 1: list<string>|null}
     */
    private static function withIncludesMerged(array $parsed, ?callable $read): array
    {
        $sources = null;
        if (array_key_exists('include', $parsed)) {
            if ($read === null) {
                throw new \InvalidArgumentException(
                    'A compose override cannot use include: here; list the services in the override itself.'
                );
            }
            ['compose' => $parsed, 'sources' => $sources] = ComposeInclude::flatten($parsed, $read);
        }

        return [$parsed, $sources];
    }

    /**
     * `services:`, `volumes:` and each entry under them with compose's tag (`!override`, `!reset`) set aside, so
     * the checks that only walk plain maps see what the tag carries; {@see withBlocksRetagged()} puts it back.
     *
     * @param  array<string, mixed>  $parsed
     * @return array{0: array<string, mixed>, 1: array<string, array{block: ?string, entries: array<string, string>}>}
     */
    private static function withBlocksUntagged(array $parsed): array
    {
        $tags = [];
        foreach (['services', 'volumes'] as $section) {
            $block = $parsed[$section] ?? null;
            $tags[$section] = ['block' => $block instanceof TaggedValue ? $block->getTag() : null, 'entries' => []];
            $entries = $block instanceof TaggedValue ? $block->getValue() : $block;
            if (! is_array($entries)) {
                continue;
            }
            foreach ($entries as $name => $entry) {
                if ($entry instanceof TaggedValue) {
                    $tags[$section]['entries'][(string) $name] = $entry->getTag();
                    $entries[$name] = $entry->getValue();
                }
            }
            $parsed[$section] = $entries;
        }

        return [$parsed, $tags];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, array{block: ?string, entries: array<string, string>}>  $tags
     * @return array<string, mixed>
     */
    private static function withBlocksRetagged(array $parsed, array $tags): array
    {
        foreach ($tags as $section => ['block' => $block, 'entries' => $entries]) {
            if (! is_array($parsed[$section] ?? null)) {
                continue;
            }
            foreach ($entries as $name => $tag) {
                if (array_key_exists($name, $parsed[$section])) {
                    $parsed[$section][$name] = new TaggedValue($tag, $parsed[$section][$name]);
                }
            }
            if ($block !== null) {
                $parsed[$section] = new TaggedValue($block, $parsed[$section]);
            }
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  list<string>  $removed
     * @param  array<string, list<?string>|string>  $env
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function withServicesHardened(array $parsed, array $removed, array $env, ?string $accountUser, ?string $projectDir): array
    {
        foreach (is_array($parsed['services'] ?? null) ? $parsed['services'] : [] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            [$clean, $dropped] = self::withoutEscapes($service, $env, $accountUser, $projectDir);
            foreach ($dropped as $what) {
                $removed[] = $name.': '.$what;
            }
            $parsed['services'][$name] = $clean;
        }

        return [$parsed, $removed];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  list<string>  $removed
     * @param  array<string, list<?string>|string>  $env
     * @param  array<string, array{block: ?string, entries: array<string, string>}>  $tags
     * @param  array{memory: ?int, defined: list<string>|null, system: bool}  $bounds
     * @return array{0: array<string, mixed>, 1: list<string>, 2: bool} whether a service changed is the third
     */
    private static function withServicesBounded(array $parsed, array $removed, array $env, ?string $accountUser, ?string $projectDir, array $tags, array $bounds): array
    {
        $held = false;
        foreach (is_array($parsed['services'] ?? null) ? $parsed['services'] : [] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            $layered = self::layersOver((string) $name, $tags['services'] ?? ['block' => null, 'entries' => []], $bounds['defined']);
            [$bounded, $reset, $changed] = self::withinBounds((string) $name, $service, $layered, $env, $accountUser, $projectDir, $bounds);
            foreach ($reset as $what) {
                $removed[] = $name.': '.$what;
            }
            $held = $held || $changed;
            $parsed['services'][$name] = $bounded;
        }

        return [$parsed, $removed, $held];
    }

    /**
     * Whether Compose merges $name into a service of the files under the override, rather than taking the override's.
     *
     * @param  array{block: ?string, entries: array<string, string>}  $tags
     * @param  list<string>|null  $defined
     */
    private static function layersOver(string $name, array $tags, ?array $defined): bool
    {
        if ($defined === null) {
            return true;
        }
        $replaced = $tags['block'] === ComposeYaml::OVERRIDE_TAG || ($tags['entries'][$name] ?? null) === ComposeYaml::OVERRIDE_TAG;

        return ! $replaced && in_array($name, $defined, true);
    }

    /**
     * A key tagged `!reset` drops the run file's value, which leaves the image's default: kept, but for the memory limit
     * the run file holds under the account's. A reset on a service the override defines has nothing to reset.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @param  array{memory: ?int, defined: list<string>|null, system: bool}  $bounds
     * @return array{0: array<string, mixed>, 1: list<string>, 2: bool} the service, the resets removed, whether it changed
     */
    private static function withinBounds(string $name, array $service, bool $layered, array $env, ?string $accountUser, ?string $projectDir, array $bounds): array
    {
        [$tag, $plain] = self::untagged($service);
        $tag ??= [];
        $resets = array_keys(array_filter($tag, static fn (string $t): bool => $t === ComposeYaml::RESET_TAG));
        $dropped = $layered ? array_intersect($resets, ['mem_limit']) : $resets;
        $removed = array_map(static fn (string $key): string => $key.' !reset', array_values(array_intersect($dropped, ['mem_limit'])));
        $plain = array_diff_key($plain, array_flip($dropped));
        $tag = array_diff_key($tag, array_flip($dropped));
        $kept = array_intersect_key($plain, array_flip(array_diff($resets, $dropped)));
        $open = array_diff_key($plain, $kept);

        $bounded = $layered
            ? ServiceHardener::withinBounds($open, $bounds['memory'], $env)
            : ServiceHardener::harden($name, $open, $bounds['memory'], $bounds['defined'] !== [], $env, $accountUser, $projectDir, null, $bounds['system']);
        if ($dropped === [] && $bounded === $open) {
            return [$service, [], false];
        }
        $merged = [];
        foreach ($plain as $key => $value) {
            if (array_key_exists($key, $kept) || array_key_exists($key, $bounded)) {
                $merged[$key] = array_key_exists($key, $kept) ? $value : $bounded[$key];
            }
        }

        return [self::retagged($merged + $bounded, $tag), $removed, true];
    }

    /**
     * The override without its entries for services the base file lacks, which compose would bring
     * back as fragments with no image. A file naming none is returned as is.
     *
     * @param  list<string>  $names
     * @return array{yaml: string, dropped: list<string>}
     */
    public static function withoutServices(string $raw, array $names): array
    {
        $parsed = $names === [] ? null : self::parse($raw);
        $dropped = [];
        foreach (is_array($parsed['services'] ?? null) ? $names : [] as $name) {
            if (array_key_exists($name, $parsed['services'])) {
                unset($parsed['services'][$name]);
                $dropped[] = $name;
            }
        }

        return ['yaml' => $dropped === [] ? $raw : Yaml::dump($parsed, 6, 2), 'dropped' => $dropped];
    }

    /**
     * The override without the services nothing under it defines and it gives no image or build, which
     * compose refuses the whole project for. An empty map dumps as `{  }`, which compose expects.
     *
     * @param  list<string>  $defined  services the files layered under it define
     * @return array{yaml: ?string, dropped: list<string>} yaml is null when the
     *                                                     file cannot be read; unchanged, byte for byte, when nothing is dropped
     */
    public static function withoutUndefinedServices(string $raw, array $defined): array
    {
        $parsed = self::parse($raw);
        if ($parsed === null) {
            return ['yaml' => null, 'dropped' => []];
        }
        $block = $parsed['services'] ?? null;
        $tag = $block instanceof TaggedValue ? $block->getTag() : null;
        $services = $block instanceof TaggedValue ? $block->getValue() : $block;
        if (! is_array($services)) {
            return ['yaml' => $raw, 'dropped' => []];
        }
        $dropped = [];
        foreach ($services as $name => $service) {
            $service = $service instanceof TaggedValue ? $service->getValue() : $service;
            $own = is_array($service) && (isset($service['image']) || isset($service['build']) || isset($service['extends']));
            if (! $own && ! in_array((string) $name, $defined, true)) {
                unset($services[$name]);
                $dropped[] = (string) $name;
            }
        }
        if ($dropped === []) {
            return ['yaml' => $raw, 'dropped' => []];
        }
        $parsed['services'] = $tag === null ? $services : new TaggedValue($tag, $services);

        return ['yaml' => Yaml::dump($parsed, 6, 2), 'dropped' => $dropped];
    }

    /**
     * Compose's `!reset` and `!override` tags are read, not rejected, so a tag is no way around the check.
     *
     * @return array<string, mixed>|null
     */
    private static function parse(string $raw): ?array
    {
        try {
            $parsed = Yaml::parse($raw, Yaml::PARSE_CUSTOM_TAGS);

            return is_array($parsed) ? $parsed : null;
        } catch (ParseException) {
            return ComposeYaml::parse($raw);
        }
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function withoutEscapes(array $service, array $env, ?string $accountUser, ?string $projectDir): array
    {
        [$tag, $plain] = self::untagged($service);

        $clean = ServiceHardener::withoutEscapes($plain, $env, $accountUser, $projectDir);

        $dropped = self::droppedFrom($plain, $clean);
        if ($dropped === []) {
            return [$service, []];
        }

        return [self::retagged($clean, $tag), $dropped];
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array{0: array<string, string>|null, 1: array<string, mixed>}
     */
    private static function untagged(array $service): array
    {
        $tag = null;
        $plain = [];
        foreach ($service as $key => $value) {
            if ($value instanceof TaggedValue) {
                $tag[$key] = $value->getTag();
                $value = $value->getValue();
            }
            $plain[$key] = $value;
        }

        return [$tag, $plain];
    }

    /**
     * Every key removed and every entry filtered out of a key that is kept. A service reported unchanged is
     * layered as written, so an entry left out here (`SYS_ADMIN` beside `CHOWN`) would survive the hardening.
     *
     * @param  array<string, mixed>  $plain
     * @param  array<string, mixed>  $clean
     * @return list<string>
     */
    private static function droppedFrom(array $plain, array $clean): array
    {
        $dropped = [];
        foreach (array_keys($plain) as $key) {
            if (! array_key_exists($key, $clean)) {
                $dropped[] = $key === 'volumes' ? 'every volume (host paths)' : (string) $key;
            }
        }
        foreach ($plain as $key => $value) {
            if (! array_key_exists($key, $clean) || $value === $clean[$key] || self::tookTheDomain((string) $key, $plain, $clean)) {
                continue;
            }
            if ($key === 'build') {
                $dropped[] = 'build sources outside the project';

                continue;
            }
            foreach (self::entriesFilteredOut($value, $clean[$key]) as $entry) {
                $dropped[] = match (true) {
                    $entry === null => (string) $key,
                    $key === 'volumes' => 'volume '.$entry,
                    default => $key.' '.$entry,
                };
            }
        }

        return $dropped;
    }

    /**
     * Whether $key is the hostname {@see ServiceHardener} folded `domainname` into: changed, nothing of it removed.
     *
     * @param  array<string, mixed>  $plain
     * @param  array<string, mixed>  $clean
     */
    private static function tookTheDomain(string $key, array $plain, array $clean): bool
    {
        return $key === 'hostname'
            && array_key_exists('domainname', $plain) && ! array_key_exists('domainname', $clean)
            && is_scalar($plain['hostname']) && is_string($clean['hostname'])
            && str_starts_with($clean['hostname'], trim((string) $plain['hostname']).'.');
    }

    /**
     * The entries of $before missing from $after: list entries by value, map entries by key (a lowered value
     * counts). A changed scalar is one null entry. `cap_add: CHOWN` read back as `[CHOWN]` loses nothing.
     *
     * @return list<?string>
     */
    private static function entriesFilteredOut(mixed $before, mixed $after): array
    {
        if (! is_array($before) && ! is_array($after)) {
            return [null];
        }
        $before = is_array($before) ? $before : [$before];
        $after = is_array($after) ? $after : [$after];
        $lost = [];
        foreach ($before as $name => $entry) {
            if (array_is_list($before) ? ! in_array($entry, $after, true) : (! array_key_exists($name, $after) || $after[$name] !== $entry)) {
                $lost[] = array_is_list($before) ? self::described($entry) : (string) $name;
            }
        }

        return $lost;
    }

    /** An entry as the run file's report writes it: an `env_file` `{path: ...}` map by its path. */
    private static function described(mixed $entry): string
    {
        $entry = $entry instanceof TaggedValue ? $entry->getValue() : $entry;
        $path = is_array($entry) ? ($entry['path'] ?? null) : null;
        $path = $path instanceof TaggedValue ? $path->getValue() : $path;
        if (is_string($path)) {
            return $path;
        }

        return is_string($entry) ? $entry : (string) json_encode($entry, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $clean
     * @param  array<string, string>|null  $tag
     * @return array<string, mixed>
     */
    private static function retagged(array $clean, ?array $tag): array
    {
        foreach ($clean as $key => $value) {
            if (isset($tag[$key])) {
                $clean[$key] = new TaggedValue($tag[$key], $value);
            }
        }

        return $clean;
    }
}
