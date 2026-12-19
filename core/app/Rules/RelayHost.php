<?php

namespace App\Rules;

use App\Lib\Http\OutboundUrl;
use App\System as EngineSystem;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A mail relay Exim may connect to. Exim connects from the engine host's network and a test send returned what the peer
 * answered, so a relay on loopback, link-local (a cloud's metadata address) or the unspecified address turned the
 * test into a port scanner and banner reader for the host itself. A relay on a private network is a usual setup and
 * passes. A name is judged by what it resolves to now, here and in the mail container, where Exim resolves it with the
 * host's /etc/hosts (the host's own name is 127.0.1.1 there, unknown here); one that resolves nowhere passes, as Exim
 * will refuse it.
 */
final class RelayHost implements ValidationRule
{
    /** @var ?Closure(string): list<string> */
    private static ?Closure $mailServerResolver = null;

    /** @var list<string> */
    private const REFUSED = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::1/128', 'fe80::/10', 'ff00::/8',
    ];

    /**
     * An IPv6 address in these carries the IPv4 address it reaches in its last 32 bits: IPv4-mapped, IPv4-translated
     * (`::ffff:0:a.b.c.d`, RFC 2765) and NAT64.
     *
     * @var list<string>
     */
    private const CARRIES_IPV4 = ['::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! UpstreamHost::isValid($value)) {
            return;
        }
        $address = self::refusedAddressOf($value);
        if ($address !== null) {
            $fail("The :attribute is {$address}, a loopback, link-local, unspecified or multicast address, which a mail relay cannot be: Exim would connect to the engine host itself. A relay on a private network passes.");
        }
    }

    public static function refusedAddressOf(string $host): ?string
    {
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return '127.0.0.1';
        }
        $numeric = self::numericIpv4($host);
        $addresses = match (true) {
            $numeric !== null => [$numeric],
            filter_var($host, FILTER_VALIDATE_IP) !== false => [$host],
            default => [...OutboundUrl::resolve($host), ...self::mailServerAddresses($host)],
        };
        foreach ($addresses as $address) {
            if (self::refuses($address)) {
                return $address;
            }
        }

        return null;
    }

    /** How the mail container resolves a name; null asks it through the broker. */
    public static function resolveInMailServerWith(?callable $resolver): void
    {
        self::$mailServerResolver = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /** @return list<string> */
    private static function mailServerAddresses(string $host): array
    {
        if (self::$mailServerResolver !== null) {
            return (self::$mailServerResolver)($host);
        }
        try {
            return app(EngineSystem::class)->exim()->mailServerAddresses($host);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The IPv4 address glibc's inet_aton() reads $host as, which is how Exim in the mail container takes a host name
     * made of numbers: `0x7f000001`, `0177.1`, `127.1` and `2130706433` are all 127.0.0.1. Null when it is not one.
     */
    public static function numericIpv4(string $host): ?string
    {
        $parts = explode('.', $host);
        if (count($parts) > 4) {
            return null;
        }
        $values = [];
        foreach ($parts as $part) {
            if (preg_match('/\A(?:0x([0-9a-f]+)|(0[0-7]*)|([1-9][0-9]*))\z/i', $part, $m) !== 1) {
                return null;
            }
            $values[] = match (true) {
                $m[1] !== '' => strlen(ltrim($m[1], '0')) > 8 ? PHP_INT_MAX : (int) hexdec($m[1]),
                ($m[2] ?? '') !== '' => strlen(ltrim($m[2], '0')) > 11 ? PHP_INT_MAX : (int) octdec($m[2]),
                default => strlen($m[3]) > 10 ? PHP_INT_MAX : (int) $m[3],
            };
        }
        $last = array_pop($values);
        $address = 0;
        foreach ($values as $value) {
            if ($value > 255) {
                return null;
            }
            $address = ($address << 8) | $value;
        }
        $bits = 8 * (4 - count($values));
        if ($last >= (1 << $bits)) {
            return null;
        }

        return (string) long2ip(($address << $bits) | $last);
    }

    private static function refuses(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && IpUtils::checkIp($address, self::CARRIES_IPV4)) {
            $address = (string) inet_ntop(substr($packed, 12));
        }

        return IpUtils::checkIp($address, self::REFUSED);
    }
}
