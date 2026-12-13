<?php

namespace Tests\Support;

/**
 * What the relay's DATA ACL (templates/config/exim/panelalpha/acl-data) answers a message, read from a sender map as
 * Exim reads it: no Exim runs in the tests, so the map is judged here the way the ACL's lookups judge it.
 */
final class EximSenderAcl
{
    public const ACCEPT = 'accept';

    public const DENY = 'deny';

    public const DEFER = 'defer';

    private const SHARED_ZONES = '/(^|\.)(panelalpha\.online|panelalpha\.direct)$/';

    /**
     * @param  string  $envelope  the envelope sender, '' for a bounce
     * @param  string|null  $from  the From header's address, null when there is none
     */
    public static function verdict(string $map, string $address, string $envelope, ?string $from): string
    {
        if ($map === '' || preg_match('/^(127\.|::1$)/', $address) === 1) {
            return self::ACCEPT;
        }
        $lines = self::lines($map);
        $kind = $lines[$address] ?? '';
        if ($kind === '') {
            return self::DEFER;
        }
        if ($kind !== 'project') {
            return self::ACCEPT;
        }

        $ok = static function (string $sender) use ($lines, $address): bool {
            $domain = strtolower(substr($sender, (int) strrpos($sender, '@') + 1));
            if (in_array($domain, self::list($lines['reserved'] ?? ''), true) || preg_match(self::SHARED_ZONES, $domain) === 1) {
                return false;
            }
            if (($lines[$address . '/any'] ?? '') === 'yes') {
                return true;
            }
            foreach (self::list($lines[$address . '/domains'] ?? '') as $own) {
                if (preg_match('/(^|\.)' . preg_quote($own, '/') . '$/', $domain) === 1) {
                    return true;
                }
            }

            return false;
        };

        $envelopeOk = $envelope === '' || $ok($envelope);
        $fromOk = $from === null ? $envelope !== '' : ! str_contains($from, ',') && $ok($from);

        return $envelopeOk && $fromOk ? self::ACCEPT : self::DENY;
    }

    /** @return array<string, string> key => value, as lsearch finds them */
    private static function lines(string $map): array
    {
        $lines = [];
        foreach (explode("\n", trim($map)) as $line) {
            [$key, $value] = array_pad(preg_split('/\s+/', $line, 2) ?: [], 2, '');
            $lines[$key] ??= $value;
        }

        return $lines;
    }

    /** @return list<string> */
    private static function list(string $value): array
    {
        return $value === '' ? [] : array_map(static fn (string $item): string => strtolower(trim($item)), explode(' : ', $value));
    }
}
