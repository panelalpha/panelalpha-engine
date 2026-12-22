<?php

namespace App\Lib\Deploy\Compose;

/**
 * A top-level volume of the local driver whose `driver_opts` bind `$PWD/<path>` is a bind of `./<path>` written the
 * long way round (repman-io/repman serves nginx's `/nginx/start.sh` from `$PWD/docker/nginx/scripts`). Each service
 * naming it gets that bind instead, so the mount checks every service bind passes judge it; the volume itself would
 * otherwise lose its `driver_opts` ({@see ServiceHardener::withoutVolumeDriverOptions()}) and mount empty.
 */
final class CheckoutBindVolumes
{
    /** `$PWD` or `${PWD}`, alone or followed by a path: the directory compose runs in, which is the checkout. */
    private const PWD_DEVICE = '#^\$(?:PWD|\{PWD\})(/.*)?$#';

    /**
     * @param  array<string, mixed>  $compose
     * @return array{0: array<string, mixed>, 1: list<string>} the file, and `volume <name>: ./<path>` per volume rewritten
     */
    public static function asServiceBinds(array $compose): array
    {
        $volumes = is_array($compose['volumes'] ?? null) ? $compose['volumes'] : [];
        $binds = [];
        foreach ($volumes as $name => $volume) {
            $bind = self::checkoutBind($volume);
            if ($bind !== null) {
                $binds[(string) $name] = $bind;
            }
        }
        if ($binds === []) {
            return [$compose, []];
        }

        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $service => $definition) {
            if (! is_array($definition) || ! is_array($definition['volumes'] ?? null)) {
                continue;
            }
            foreach ($definition['volumes'] as $i => $mount) {
                $compose['services'][$service]['volumes'][$i] = self::rewritten($mount, $binds);
            }
        }

        $rewritten = [];
        foreach ($binds as $name => $bind) {
            unset($compose['volumes'][$name]);
            $rewritten[] = "volume {$name}: {$bind['source']}".($bind['read_only'] ? ' (read-only)' : '');
        }
        if ($compose['volumes'] === []) {
            unset($compose['volumes']);
        }

        return [$compose, $rewritten];
    }

    /** The path $volume binds, relative to the checkout, or null when it is no bind of one under `$PWD`. */
    public static function sourceOf(mixed $volume): ?string
    {
        return self::checkoutBind($volume)['source'] ?? null;
    }

    /**
     * `./<path>` when $volume binds a path under `$PWD`, read-only when its `o` says `ro`; null for anything else, a
     * tmpfs, an absolute device or an external volume among them, which keep what
     * {@see ServiceHardener::withoutVolumeDriverOptions()} does to them.
     *
     * @return array{source: string, read_only: bool}|null
     */
    private static function checkoutBind(mixed $volume): ?array
    {
        if (! is_array($volume) || ! is_array($volume['driver_opts'] ?? null) || ($volume['external'] ?? false)) {
            return null;
        }
        $driver = strtolower(trim((string) ($volume['driver'] ?? 'local')));
        $options = $volume['driver_opts'];
        $type = strtolower(trim((string) ($options['type'] ?? 'none')));
        $o = (string) ($options['o'] ?? '');
        if ($driver !== 'local' || ! in_array($type, ['none', 'bind', ''], true)
            || preg_match('/(^|,)\s*r?bind\s*(,|$)/', $o) !== 1
            || preg_match(self::PWD_DEVICE, trim((string) ($options['device'] ?? '')), $m) !== 1) {
            return null;
        }
        $path = trim($m[1] ?? '', '/');

        return [
            'source' => $path === '' ? '.' : './'.$path,
            'read_only' => preg_match('/(^|,)\s*ro\s*(,|$)/', $o) === 1,
        ];
    }

    /**
     * A mount of one of $binds as a bind of its source, the target and a read-only flag kept (or set, when the
     * volume itself was read-only); `nocopy` and volume-only options go, since Compose refuses them on a bind.
     *
     * @param  array<string, array{source: string, read_only: bool}>  $binds  volume name => its bind
     */
    private static function rewritten(mixed $mount, array $binds): mixed
    {
        if (is_string($mount)) {
            $fields = explode(':', $mount);
            if (count($fields) < 2 || ! isset($binds[$fields[0]])) {
                return $mount;
            }
            $bind = $binds[$fields[0]];
            $modes = array_values(array_filter(
                explode(',', $fields[2] ?? ''),
                static fn (string $mode): bool => in_array($mode, ['ro', 'rw', 'z', 'Z'], true) && ! ($bind['read_only'] && $mode === 'rw')
            ));
            if ($bind['read_only'] && ! in_array('ro', $modes, true)) {
                $modes[] = 'ro';
            }

            return $bind['source'].':'.$fields[1].($modes === [] ? '' : ':'.implode(',', $modes));
        }
        if (! is_array($mount) || strtolower((string) ($mount['type'] ?? 'volume')) !== 'volume'
            || ! isset($binds[(string) ($mount['source'] ?? '')])) {
            return $mount;
        }
        $volume = $binds[(string) $mount['source']];
        $bind = ['type' => 'bind', 'source' => $volume['source']] + $mount;
        unset($bind['volume']);
        if ($volume['read_only']) {
            $bind['read_only'] = true;
        }

        return $bind;
    }
}
