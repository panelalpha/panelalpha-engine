<?php

namespace App\Rules;

use App\Lib\Http\OutboundUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A mail relay Exim may connect to. Exim connects from the engine host's network and a test send returned what the peer
 * answered, so a relay on loopback, link-local (a cloud's metadata address) or the unspecified address turned the
 * test into a port scanner and banner reader for the host itself. A relay on a private network is a usual setup and
 * passes. A name is judged by what it resolves to now; one that does not resolve passes, as Exim will refuse it.
 */
final class RelayHost implements ValidationRule
{
    /** @var list<string> */
    private const REFUSED = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::1/128', 'fe80::/10', 'ff00::/8',
    ];

    /** @var list<string> an IPv6 address in these carries the IPv4 address it reaches in its last 32 bits */
    private const CARRIES_IPV4 = ['::ffff:0:0/96', '64:ff9b::/96'];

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
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : OutboundUrl::resolve($host);
        foreach ($addresses as $address) {
            if (self::refuses($address)) {
                return $address;
            }
        }

        return null;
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
