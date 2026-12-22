<?php

namespace App\Lib\Http;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\Lib\Net\EgressRefusedException;
use App\Lib\Net\ResolvedTarget;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A guard so a caller-supplied URL cannot reach what core reaches over HTTP: the metadata service, the cache
 * registry, sites-phpmyadmin, host services. Callers pin the checked address ({@see pin}) and re-check every redirect.
 */
final class OutboundUrl
{
    /** Matches the deploy probe and the MCP download: enough for a release asset. */
    public const MAX_REDIRECTS = 5;

    /** Largest download either one accepts, in bytes. */
    public const MAX_DOWNLOAD_BYTES = 2147483648;

    /** The schemes the engine fetches over. */
    public const DEFAULT_SCHEMES = ['https', 'http'];

    /** The IPv4 side of what EGRESS_ALLOW_PRIVATE may allow, as network and prefix length. */
    private const PRIVATE_IPV4_RANGES = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

    /** The documentation networks (RFC 5737): not internal, but never a real server either. */
    private const DOCUMENTATION_IPV4_RANGES = ['192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24'];

    /** The IPv4 ranges refused even for an allow-listed name: loopback, link-local, multicast, reserved, documentation. */
    private const ALWAYS_REFUSED_IPV4_RANGES = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '198.18.0.0/15', '224.0.0.0/4', '240.0.0.0/4',
        ...self::DOCUMENTATION_IPV4_RANGES,
    ];

    /** The well-known NAT64 prefix (RFC 6052): its last 32 bits are the IPv4 address it reaches. */
    private const NAT64_PREFIX = ['64:ff9b::', 96];

    /**
     * The IPv6 counterparts of TenantNetwork::REFUSED_RANGES and the IANA
     * special-purpose blocks that are not globally reachable: network, prefix length, private.
     */
    private const REFUSED_IPV6_RANGES = [
        'loopback' => ['::1', 128, false],
        'unspecified' => ['::', 128, false],
        'IPv4-mapped' => ['::ffff:0:0', 96, false],
        'IPv4-compatible' => ['::', 96, false],
        'local-use NAT64' => ['64:ff9b:1::', 48, true],
        'discard-only' => ['100::', 64, false],
        'dummy prefix' => ['100:0:0:1::', 64, false],
        'IETF protocol assignments, Teredo, benchmarking' => ['2001::', 23, false],
        'documentation' => ['2001:db8::', 32, false],
        '6to4' => ['2002::', 16, false],
        'documentation 3fff::/20' => ['3fff::', 20, false],
        'segment routing' => ['5f00::', 16, false],
        'unique local' => ['fc00::', 7, true],
        'site local' => ['fec0::', 10, true],
        'link local' => ['fe80::', 10, false],
        'multicast' => ['ff00::', 8, false],
    ];

    /** @var (callable(string): list<string>)|null a resolver a test can substitute for DNS */
    private static $resolver = null;

    /** @var ?bool a policy a test can substitute for config('egress.allow_private') */
    private static ?bool $allowPrivateForTests = null;

    /** @var ?list<string> a policy a test can substitute for config('egress.allow_hosts') */
    private static ?array $allowHostsForTests = null;

    /**
     * @param  (callable(string): list<string>)|null  $resolver
     */
    public static function setResolverForTests(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * @param  ?bool  $allowPrivate  null restores the configured policy
     * @param  ?list<string>  $allowHosts  null restores the configured policy
     */
    public static function setPolicyForTests(?bool $allowPrivate, ?array $allowHosts): void
    {
        self::$allowPrivateForTests = $allowPrivate;
        self::$allowHostsForTests = $allowHosts;
    }

    /** Whether an operator allows the engine to fetch private (RFC1918 and ULA) addresses. */
    public static function allowsPrivate(): bool
    {
        if (self::$allowPrivateForTests !== null) {
            return self::$allowPrivateForTests;
        }

        return (bool) self::configured('allow_private', false);
    }

    /** Whether this host name is on the operator's allow list; a literal address never is. */
    public static function allowsHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        foreach (self::$allowHostsForTests ?? self::configuredHosts() as $allowed) {
            if (strtolower(trim($allowed, '[]')) === $host) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $schemes
     *
     * @throws EgressRefusedException when the scheme is not one of $schemes, the host is
     *                                missing, or the host resolves to an address the engine must not contact
     */
    public static function assertAllowed(string $url, array $schemes = self::DEFAULT_SCHEMES): ResolvedTarget
    {
        return self::target($url, $schemes);
    }

    /** Whether a URL would be allowed, without throwing. */
    public static function isAllowed(string $url, array $schemes = self::DEFAULT_SCHEMES): bool
    {
        try {
            self::target($url, $schemes);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The checked target of $url: its host, port and every address it resolved
     * to. The address list is empty when the host is a literal.
     *
     * @param  list<string>  $schemes
     *
     * @throws EgressRefusedException
     */
    public static function target(string $url, array $schemes = self::DEFAULT_SCHEMES): ResolvedTarget
    {
        [$host, $port] = self::parse($url, $schemes);

        return new ResolvedTarget($url, $host, $port, self::checkedAddresses($host));
    }

    /**
     * A `curl --resolve host:port:address` value pinning the connection to an address checked here, so a
     * rebinding DNS server cannot answer differently next time; null for a literal address.
     *
     * @param  list<string>  $schemes
     *
     * @throws EgressRefusedException when the host is refused or does not resolve
     */
    public static function pin(string $url, array $schemes = self::DEFAULT_SCHEMES): ?string
    {
        return self::target($url, $schemes)->pin();
    }

    /**
     * Every A and AAAA record for a host, as strings. IPv6 is asked of
     * `dns_get_record` because `gethostbynamel` is IPv4-only.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values(array_unique((self::$resolver)($host)));
        }

        $ipv4 = @gethostbynamel($host);
        $addresses = [...(is_array($ipv4) ? $ipv4 : []), ...self::ipv6Addresses($host)];

        return array_values(array_unique($addresses));
    }

    /** @return list<string> */
    private static function ipv6Addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }

        $addresses = [];
        foreach ($records as $record) {
            if (is_string($record['ipv6'] ?? null) && $record['ipv6'] !== '') {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    /**
     * The first address core must not contact: the host itself when it is a
     * literal, else the first such record it resolves to. Null when none is.
     */
    public static function refusedAddressOf(string $host): ?string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::refusesAddress($host) ? $host : null;
        }

        return self::firstRefused(self::resolve($host), self::allowsHost($host));
    }

    /**
     * The first address of $host that no setting lets core contact (loopback, link-local, multicast, reserved,
     * documentation), as {@see refusedAddressOf()} but with the private ranges left to the caller; null when there is
     * none, or the name does not resolve.
     */
    public static function neverReachableAddressOf(string $host): ?string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::refusesForAllowedHost($host) ? $host : null;
        }

        return self::firstRefused(self::resolve($host), true);
    }

    /**
     * IPv4 goes through {@see TenantNetwork::refuses()} and the documentation
     * ranges; IPv6 mirrors them, and a NAT64 address is judged as the IPv4 address it reaches.
     */
    public static function refusesAddress(string $address): bool
    {
        return self::refusesUnder($address, self::allowsPrivate());
    }

    /** Whether an address is internal whatever the operator allows core: what a project's own network never reaches. */
    public static function isInternal(string $address): bool
    {
        return self::refusesUnder($address, false);
    }

    private static function refusesUnder(string $address, bool $allowPrivate): bool
    {
        $address = self::translated(trim($address, '[]'));

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if ($allowPrivate && IpUtils::checkIp($address, self::PRIVATE_IPV4_RANGES)) {
                return false;
            }

            return TenantNetwork::refuses($address) || IpUtils::checkIp($address, self::DOCUMENTATION_IPV4_RANGES);
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::refusesIpv6($address, $allowPrivate);
        }

        return true;
    }

    /** What stays refused for an allow-listed name: everything but the private ranges. */
    private static function refusesForAllowedHost(string $address): bool
    {
        $address = self::translated(trim($address, '[]'));
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return IpUtils::checkIp($address, self::ALWAYS_REFUSED_IPV4_RANGES);
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::refusesIpv6($address, true);
        }

        return true;
    }

    /** A NAT64 address as the IPv4 address it reaches; any other address as it is. */
    private static function translated(string $address): string
    {
        [$prefix, $bits] = self::NAT64_PREFIX;
        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? (string) inet_pton($address) : '';
        if (strlen($packed) !== 16 || ! self::inRange($packed, (string) inet_pton($prefix), $bits)) {
            return $address;
        }

        return (string) inet_ntop(substr($packed, 12));
    }

    /** IPv4-mapped and IPv4-compatible are refused whole: they are how an IPv4 metadata address is often written. */
    private static function refusesIpv6(string $address, bool $allowPrivate): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        foreach (self::REFUSED_IPV6_RANGES as [$network, $bits, $private]) {
            if ($private && $allowPrivate) {
                continue;
            }
            if (self::inRange($packed, (string) inet_pton($network), $bits)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $address, string $network, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $remainder) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /**
     * The host and effective port of a URL, or a refusal when it has no host or
     * a scheme the engine does not fetch over.
     *
     * @param  list<string>  $schemes
     * @return array{0: string, 1: int}
     *
     * @throws EgressRefusedException
     */
    private static function parse(string $url, array $schemes): array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! in_array($scheme, $schemes, true) || $host === '') {
            throw new EgressRefusedException(
                'The URL scheme must be one of '.implode(', ', $schemes).', and it must name a host.'
            );
        }

        $host = trim($host, '[]');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));

        return [$host, $port];
    }

    /**
     * Every address $host resolves to, each checked; empty for a literal address, checked too.
     * An allow-listed name is resolved and checked against the narrower rule.
     *
     * @return list<string>
     *
     * @throws EgressRefusedException
     */
    private static function checkedAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::refusesAddress($host)) {
                throw self::refusal($host);
            }

            return [];
        }

        return self::resolvedAndChecked($host, self::allowsHost($host));
    }

    /**
     * Refused when *any* record is internal, so a rebind mixing a public and an internal address does not get through.
     *
     * @return non-empty-list<string>
     *
     * @throws EgressRefusedException
     */
    private static function resolvedAndChecked(string $host, bool $allowListed): array
    {
        $addresses = self::resolve($host);
        if ($addresses === []) {
            throw new \InvalidArgumentException("The host {$host} could not be resolved.");
        }
        $refused = self::firstRefused($addresses, $allowListed);
        if ($refused !== null) {
            throw self::refusal($refused, $host, $allowListed);
        }

        return $addresses;
    }

    /** @param list<string> $addresses */
    private static function firstRefused(array $addresses, bool $allowListed = false): ?string
    {
        foreach ($addresses as $address) {
            if ($allowListed ? self::refusesForAllowedHost($address) : self::refusesAddress($address)) {
                return $address;
            }
        }

        return null;
    }

    private static function refusal(string $address, ?string $host = null, bool $allowListed = false): EgressRefusedException
    {
        $where = $host === null || $host === $address
            ? "{$address} is an address this engine does not fetch from."
            : "{$host} resolves to {$address}, which this engine does not fetch from.";
        $hint = match (true) {
            $allowListed => ' EGRESS_ALLOW_HOSTS does not allow loopback, link-local, multicast or reserved addresses.',
            self::privateSettingWouldAllow($address) => ' Set EGRESS_ALLOW_PRIVATE=true to allow a private address.',
            default => ' No setting allows it: loopback, link-local, multicast, reserved and documentation addresses are never fetched from.',
        };

        return new EgressRefusedException($where.$hint);
    }

    /**
     * Whether EGRESS_ALLOW_PRIVATE=true would let core fetch from $address: only a private range (RFC 1918, ULA,
     * site-local, local-use NAT64) that is not allowed yet. Advising it for the loopback or the metadata address
     * sent the operator to a setting that never allows them.
     */
    private static function privateSettingWouldAllow(string $address): bool
    {
        if (self::allowsPrivate()) {
            return false;
        }
        $address = self::translated(trim($address, '[]'));
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return IpUtils::checkIp($address, self::PRIVATE_IPV4_RANGES);
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return ! self::refusesIpv6($address, true);
        }

        return false;
    }

    /** A comma list from config, tolerant of a bare PHPUnit run with no booted application. */
    private static function configuredHosts(): array
    {
        $value = self::configured('allow_hosts', []);

        return is_array($value) ? array_values(array_filter($value, static fn (mixed $h): bool => is_string($h))) : [];
    }

    private static function configured(string $key, mixed $default): mixed
    {
        if (! function_exists('config')) {
            return $default;
        }

        try {
            return config('egress.'.$key, $default) ?? $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    /** Resolve a possibly-relative Location against the URL it came from. */
    public static function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $location;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = $parts['path'] ?? '/';
        $dir = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin.$dir.$location;
    }
}
