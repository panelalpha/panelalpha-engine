<?php

namespace App\Lib\Domains;

/**
 * A domain's redirect URL as it goes into a `Location:` header: a header carries ASCII only, so a Unicode host is
 * written in punycode and any other non-ASCII byte percent-encoded.
 */
final class RedirectTarget
{
    public static function ascii(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && $host !== '' && preg_match('/[^\x00-\x7F]/', $host) === 1) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $at = strpos($url, $host);
                if ($at !== false) {
                    $url = substr_replace($url, $ascii, $at, strlen($host));
                }
            }
        }

        return (string) preg_replace_callback('/[^\x00-\x7F]+/', static fn (array $m): string => rawurlencode($m[0]), $url);
    }

    /**
     * The lower-case ASCII host the URL names, or null when it names none.
     */
    public static function host(string $url): ?string
    {
        $host = parse_url(self::ascii($url), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower(rtrim($host, '.')) : null;
    }
}
