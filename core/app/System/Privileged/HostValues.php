<?php

namespace App\System\Privileged;

/** Host command values. Like {@see Arguments}, they refuse only what a command could misread. */
final class HostValues
{
    private const INTERFACE = '/\A[A-Za-z0-9][A-Za-z0-9_.:@-]{0,31}\z/';

    private const PORTS = '/\A[0-9]+(?::[0-9]+)?(?:,[0-9]+(?::[0-9]+)?)*\z/';

    private const PROTOCOL = '/\A[a-z0-9]+\z/';

    private const COMMENT_REFUSED = '/[\'\r\n\x00]/';

    private const URL = '~\Ahttps?://[^\s\x00-\x1f\x7f]+\z~i';

    private const DEVICE = '~\A/dev/[A-Za-z0-9][A-Za-z0-9_.:/-]*\z~';

    private const UFW_ACTIONS = ['allow', 'deny', 'reject', 'limit'];

    private const RULE_DIRECTIONS = ['in', 'out'];

    private const TRUSTED_LINE = '/\A(\S+)(?: # [^\r\n\x00]*)?\z/';

    public static function family(int $family): string
    {
        if ($family !== 4 && $family !== 6) {
            throw InvalidArgument::of('IP family', (string) $family);
        }

        return (string) $family;
    }

    public static function address(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw InvalidArgument::of('IP address', $address);
        }

        return $address;
    }

    public static function ipv4(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw InvalidArgument::of('IPv4 address', $address);
        }

        return $address;
    }

    /** `address/mask`, the mask within the address's own family. */
    public static function network(string $address, int $mask): string
    {
        $bits = str_contains(self::address($address), ':') ? 128 : 32;
        if ($mask < 0 || $mask > $bits) {
            throw InvalidArgument::of('network mask', (string) $mask);
        }

        return $address.'/'.$mask;
    }

    /** An address, or a range of them, as a firewall rule or a ban names one. */
    public static function addressOrNetwork(string $value): string
    {
        [$address, $mask] = array_pad(explode('/', $value, 2), 2, null);
        if ($mask === null) {
            return self::address($value);
        }
        if (preg_match('/\A[0-9]{1,3}\z/', $mask) !== 1) {
            throw InvalidArgument::of('network', $value);
        }
        self::network($address, (int) $mask);

        return $value;
    }

    public static function interface(string $name): string
    {
        return self::matching(self::INTERFACE, 'network interface', $name);
    }

    public static function url(string $url): string
    {
        return self::matching(self::URL, 'URL', $url);
    }

    public static function device(string $device): string
    {
        if (preg_match(self::DEVICE, $device) !== 1 || str_contains($device, '/../')) {
            throw InvalidArgument::of('block device', $device);
        }

        return $device;
    }

    public static function positive(int $number, string $kind): string
    {
        if ($number < 1) {
            throw InvalidArgument::of($kind, (string) $number);
        }

        return (string) $number;
    }

    public static function count(int $number, string $kind): string
    {
        if ($number < 0) {
            throw InvalidArgument::of($kind, (string) $number);
        }

        return (string) $number;
    }

    /** A CPU count as `docker update --cpus` takes it: a plain decimal above zero, since Docker reads 0 as no change. */
    public static function cpus(int|float $cpus): string
    {
        $decimal = is_finite((float) $cpus) && $cpus > 0 ? rtrim(rtrim(sprintf('%.6F', (float) $cpus), '0'), '.') : '0';
        if ($decimal === '0') {
            throw InvalidArgument::of('CPU limit', (string) $cpus);
        }

        return $decimal;
    }

    /**
     * A ufw rule's values in the broker's order: scope (`host` or `published`), direction (`in` or `out` on the host,
     * null on published ports), protocol, source and destination (null for any), ports; '' for a value not given.
     *
     * @return list<string>
     */
    public static function ufwRule(string $scope, ?string $direction, ?string $protocol, ?string $source, ?string $destination, ?string $port): array
    {
        return [
            ...self::rulePlace($scope, $direction),
            $protocol === null ? '' : self::matching(self::PROTOCOL, 'protocol', $protocol),
            $source === null ? 'any' : self::addressOrNetwork($source),
            $destination === null ? 'any' : self::addressOrNetwork($destination),
            $port === null ? '' : self::matching(self::PORTS, 'ports', $port),
        ];
    }

    public static function ufwAction(string $action): string
    {
        if (! in_array($action, self::UFW_ACTIONS, true)) {
            throw InvalidArgument::of('firewall rule action', $action);
        }

        return $action;
    }

    /** One line without a ', '' for none. */
    public static function ufwComment(?string $comment): string
    {
        if ($comment !== null && preg_match(self::COMMENT_REFUSED, $comment) === 1) {
            throw InvalidArgument::of('rule comment', $comment);
        }

        return $comment ?? '';
    }

    /** One `address # comment` line per entry, as UfwFirewall writes it. */
    public static function trustedList(string $list): string
    {
        $lines = $list === '' ? [] : explode("\n", rtrim($list, "\n"));
        if ($list !== '' && ! str_ends_with($list, "\n")) {
            throw InvalidArgument::of('trusted list', $list);
        }
        foreach ($lines as $line) {
            if (preg_match(self::TRUSTED_LINE, $line, $match) !== 1) {
                throw InvalidArgument::of('trusted list line', $line);
            }
            self::addressOrNetwork($match[1]);
        }

        return $list;
    }

    /** @return list<string> */
    private static function rulePlace(string $scope, ?string $direction): array
    {
        $placed = match ($scope) {
            'host' => in_array($direction, self::RULE_DIRECTIONS, true),
            'published' => $direction === null,
            default => throw InvalidArgument::of('firewall rule scope', $scope),
        };
        if (! $placed) {
            throw InvalidArgument::of('firewall rule direction', (string) $direction);
        }

        return [$scope, $direction ?? ''];
    }

    private static function matching(string $pattern, string $kind, string $value): string
    {
        if (preg_match($pattern, $value) !== 1) {
            throw InvalidArgument::of($kind, $value);
        }

        return $value;
    }
}
