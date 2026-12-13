<?php

namespace App\Rules;

/** The hostname grammar every domain field is validated against, for a `regex:` rule. */
final class DomainName
{
    /**
     * The longest name a domain may have. DNS allows 253 octets, but the engine names files after a domain: its vhost
     * `<name>.conf` is staged as `<name>.conf.tmp-<16 hex>` before the rename, and a file name is at most 255 bytes.
     * A longer name would fail every vhost write with "File name too long", and as one webserver rebuild writes every
     * site's vhost, it would stop the rebuild of every other project on the host too.
     */
    public const MAX_LENGTH = 229;

    /** The D modifier: `$` must not match before a trailing newline. Labels 1-63 characters, the TLD letters only. */
    public const REGEX = '/^(?!:\/\/)(?=.{1,229}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD';

    /** A name checked the way an alias is: a hostname, no longer than {@see MAX_LENGTH}. */
    public static function isHostname(mixed $name): bool
    {
        return is_string($name)
            && strlen($name) <= self::MAX_LENGTH
            && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * A name an alias may have: a hostname of at least two labels. A single label (`com`, `intranet`) went into the
     * vhost's `server_name` and served every request for that bare name from the customer's site.
     */
    public static function isAliasName(mixed $name): bool
    {
        return self::isHostname($name) && str_contains(trim((string) $name, '.'), '.');
    }
}
