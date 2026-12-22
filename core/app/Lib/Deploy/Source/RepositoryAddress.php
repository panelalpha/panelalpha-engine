<?php

namespace App\Lib\Deploy\Source;

use App\Lib\Http\OutboundUrl;
use App\Lib\Net\EgressRefusedException;
use App\Models\IpSubnet;
use App\Models\Setting;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Whether a repository host is one core must not connect to: the {@see OutboundUrl} guard for the git
 * remotes core contacts itself. The deploy runs in the account's DinD, whose network refuses those ranges.
 */
final class RepositoryAddress
{
    /** The stable code of a remote only a private address answers for, which git in a project's container cannot reach. */
    public const PRIVATE_REMOTE = 'git_remote_private';

    /**
     * The reason a repository URL must not be contacted, or null when it may.
     *
     * @param  string  $field  the field to report the problem under
     * @return ?array<string, mixed>
     */
    public static function problem(string $repoUrl, string $field = 'source'): ?array
    {
        $host = self::host($repoUrl);
        if ($host === null) {
            return null;
        }

        $reason = self::refusalOf($host);
        if ($reason === null) {
            return null;
        }

        return [
            'field' => $field,
            'code' => 'host_refused',
            'message' => $reason,
            'expected' => 'a repository on a public address',
            'examples' => ['https://github.com/owner/repo.git'],
        ];
    }

    /** Why core must not contact $host, or null when it may. */
    private static function refusalOf(string $host): ?string
    {
        try {
            self::checkedAddress($host);
        } catch (EgressRefusedException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * The address core may connect to for $host ($host itself when literal), resolved once so the caller pins
     * to it; OutboundUrl::target() refuses an internal or unresolvable host, which closes numeric IPv4 forms.
     *
     * @throws EgressRefusedException with the reason, when core must not contact $host
     */
    public static function checkedAddress(string $host): string
    {
        try {
            $address = OutboundUrl::target(self::checkedUrl($host))->address() ?? $host;
        } catch (EgressRefusedException $e) {
            // The guard's sentence names the refused address and the setting that would allow it, if any
            // (EGRESS_ALLOW_PRIVATE for a private range); a sentence built here would drop that advice.
            throw OutboundUrl::refusedAddressOf($host) === null ? new EgressRefusedException(self::unresolved($host)) : $e;
        } catch (\InvalidArgumentException) {
            throw new EgressRefusedException(self::unresolved($host));
        }

        if (self::isEngineAddress($address) && ! OutboundUrl::allowsHost($host)) {
            throw new EgressRefusedException(
                "{$address} is this engine's own address, which it does not fetch from: a remote there reaches the "
                .'engine\'s own services. A repository on a project of this engine needs its name in EGRESS_ALLOW_HOSTS.'
            );
        }

        return $address;
    }

    /**
     * The host's public addresses are not in the ranges the guard refuses, yet a remote on them reaches what listens on
     * the host itself, the engine's API and admin ports among them, as loopback would.
     */
    private static function isEngineAddress(string $address): bool
    {
        $address = trim($address, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        try {
            $own = array_filter([trim((string) Setting::get('default_ipv4')), trim((string) Setting::get('default_ipv6'))]);
        } catch (Throwable) {
            $own = [];
        }
        if (in_array(inet_pton($address), array_map(static fn (string $ip): string|false => @inet_pton($ip), $own), true)) {
            return true;
        }

        try {
            $subnets = IpSubnet::query()->get()->map(fn (IpSubnet $subnet): string => $subnet->getCidr())->all();
        } catch (Throwable) {
            return false;
        }

        return $subnets !== [] && IpUtils::checkIp($address, $subnets);
    }

    /** A URL carrying the host to the guard; only its host is read. */
    private static function checkedUrl(string $host): string
    {
        return 'https://'.(str_contains($host, ':') ? '['.$host.']' : $host).'/';
    }

    private static function unresolved(string $host): string
    {
        return "{$host} does not resolve, so this engine cannot check it and does not fetch from it.";
    }

    /** Whether a repository URL core would contact resolves to a refused address. */
    public static function refused(string $repoUrl): bool
    {
        return self::problem($repoUrl) !== null;
    }

    /**
     * Why git in a project's own container cannot reach a repository, or null when nothing says so. The tenant network
     * refuses every internal address, and EGRESS_ALLOW_PRIVATE and EGRESS_ALLOW_HOSTS open them to core alone: opened
     * to a project they would be open to its code too. This server's own addresses answer there on the web ports.
     */
    public static function containerRefusal(string $repoUrl): ?string
    {
        $host = self::host($repoUrl);
        if ($host === null) {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : OutboundUrl::resolve($host);
        foreach ($addresses as $address) {
            if (! OutboundUrl::isInternal($address) || self::isEngineAddress($address)) {
                return null;
            }
        }

        return $addresses === [] ? null : "{$host} is on a private network ({$addresses[0]}), which a project's own "
            .'container cannot reach, and git for this project runs there. EGRESS_ALLOW_PRIVATE and EGRESS_ALLOW_HOSTS '
            .'let only the engine itself fetch from it. Use a repository on a public address.';
    }

    /** The host of a git remote, or null when it is not a remote with a host. */
    public static function host(string $repoUrl): ?string
    {
        $raw = trim($repoUrl);
        if ($raw === '') {
            return null;
        }

        if (GitRepoInput::isSsh($raw)) {
            return self::sshHost($raw);
        }

        $host = parse_url(GitRepoInput::normalise($raw), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? self::unbracket($host) : null;
    }

    /**
     * GitRepoInput::sshHost() gives `[host]:port` off port 22; only the host is kept.
     */
    private static function sshHost(string $raw): ?string
    {
        $ssh = GitRepoInput::sshHost($raw);

        return $ssh === null ? null : self::unbracket(preg_replace('/^\[([^\]]+)\].*$/', '$1', $ssh) ?? $ssh);
    }

    private static function unbracket(string $host): string
    {
        return trim($host, '[]');
    }
}
