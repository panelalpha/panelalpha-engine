<?php

namespace App\Lib\Mail;

use Closure;

/**
 * The DNS records mail sent from a domain on this host needs, and whether they are published.
 * The engine does not sign mail: DKIM comes from a relay, which names its selector.
 *
 * @psalm-type MailDnsRecord = array{
 *   type: string,
 *   host: ?string,
 *   record_type: string,
 *   expected: ?string,
 *   note: string,
 *   status?: string,
 *   found?: list<string>,
 *   problem?: ?string,
 * }
 */
final class MailDnsRecords
{
    /** The SPF include each relay asks its senders to publish. */
    public const RELAY_SPF_INCLUDES = [
        'sendgrid' => 'sendgrid.net',
        'mailchannels' => 'relay.mailchannels.net',
        'amazon_ses' => 'amazonses.com',
    ];

    /** The smarthost providers Exim relays through; any other value would send directly from this host. */
    public const RELAYS = ['sendgrid', 'mailchannels', 'amazon_ses', 'smtp'];

    public const DMARC_START = 'v=DMARC1; p=none';

    /**
     * @param  Closure(string, int): (array<int, array<string, mixed>>|false)  $resolve  dns_get_record()'s shape
     */
    public function __construct(private Closure $resolve) {}

    public static function usingDns(): self
    {
        return new self(static fn (string $name, int $type): array|false => @dns_get_record($name, $type));
    }

    /** The relay as Exim is configured for it: '' when mail leaves this host directly. */
    public static function relay(string $smarthostProvider): string
    {
        return in_array($smarthostProvider, self::RELAYS, true)
            ? $smarthostProvider
            : '';
    }

    /**
     * The public addresses mail sent directly leaves from: the default IPv4 (through the NAT map) and IPv6.
     *
     * @param  array<string, string>  $localToPublic
     * @return list<string>
     */
    public static function hostAddresses(?string $ipv4, ?string $ipv6, array $localToPublic): array
    {
        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $ips = [];
        $ipv4 = trim((string) $ipv4);
        $ipv4 = $localToPublic[$ipv4] ?? $ipv4;
        if (filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $public) !== false) {
            $ips[] = $ipv4;
        }
        $ipv6 = trim((string) $ipv6);
        if (filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | $public) !== false) {
            $ips[] = $ipv6;
        }

        return $ips;
    }

    /**
     * Every address this host is known by, private ones included: an MX naming any of them points at this host.
     *
     * @param  array<string, string>  $localToPublic
     * @return list<string>
     */
    public static function ownAddresses(?string $ipv4, ?string $ipv6, array $localToPublic): array
    {
        $ips = [];
        $ipv4 = trim((string) $ipv4);
        foreach ([$ipv4, $localToPublic[$ipv4] ?? '', trim((string) $ipv6)] as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[] = self::canonicalIp($ip);
            }
        }

        return array_values(array_unique($ips));
    }

    /** The domain mail from $domain is sent as, which is the domain itself: the relay keeps a project's own domain. */
    public static function sendingDomain(string $domain): string
    {
        return strtolower(trim($domain));
    }

    /**
     * @param  string  $relay  the mail relay's smarthost_provider: '' sends directly
     * @param  list<string>  $hostIps  the host's public addresses, for direct sending
     * @return list<MailDnsRecord>
     */
    public function expected(string $sendingDomain, string $relay, array $hostIps, ?string $dkimSelector = null): array
    {
        return [
            $this->spf($sendingDomain, $relay, $hostIps),
            $this->dkim($sendingDomain, $relay, $dkimSelector),
            [
                'type' => 'dmarc',
                'host' => '_dmarc.'.$sendingDomain,
                'record_type' => 'TXT',
                'expected' => self::DMARC_START,
                'note' => 'p=none only reports; tighten it to quarantine or reject once the reports show every sender passing.',
            ],
            [
                'type' => 'mx',
                'host' => $sendingDomain,
                'record_type' => 'MX',
                'expected' => null,
                'note' => 'This host receives no mail. Receivers check that a sending domain accepts mail, '
                    .'so point its MX at the mailbox provider that should get replies and bounces.',
            ],
        ];
    }

    /**
     * {@see expected()} with each record looked up: status (ok, missing, wrong, unknown), what was found, what is wrong.
     *
     * @param  list<string>  $hostIps
     * @param  list<string>  $ownAddresses  every address of this host ({@see ownAddresses()}), whatever the relay
     * @return list<MailDnsRecord>
     */
    public function check(string $sendingDomain, string $relay, array $hostIps, ?string $dkimSelector = null, array $ownAddresses = []): array
    {
        $records = $this->expected($sendingDomain, $relay, $hostIps, $dkimSelector);
        foreach ($records as $i => $record) {
            $records[$i] = $record + match ($record['type']) {
                'spf' => $this->checkSpf($sendingDomain, $relay, $hostIps),
                'dkim' => $this->checkDkim($record['host'], $relay),
                'dmarc' => $this->checkDmarc($sendingDomain),
                default => $this->checkMx($sendingDomain, $ownAddresses),
            };
        }

        return $records;
    }

    /**
     * @param  list<string>  $hostIps
     * @return MailDnsRecord
     */
    private function spf(string $domain, string $relay, array $hostIps): array
    {
        $mechanisms = [];
        if ($relay === '') {
            foreach ($hostIps as $ip) {
                $mechanisms[] = (str_contains($ip, ':') ? 'ip6:' : 'ip4:').$ip;
            }
        } elseif (isset(self::RELAY_SPF_INCLUDES[$relay])) {
            $mechanisms[] = 'include:'.self::RELAY_SPF_INCLUDES[$relay];
        }

        $note = 'One SPF record per domain: if it already has one, add '
            .($mechanisms !== [] ? implode(' ', $mechanisms) : "the relay's include")
            .' to it instead of publishing a second.';
        if ($relay === '' && $hostIps === []) {
            $note = 'This host has no public address on record, so the engine cannot say which address to authorise.';
        } elseif ($relay !== '' && $mechanisms === []) {
            $note = "Your SMTP relay's documentation names the include to put in this record. ".$note;
        }

        return [
            'type' => 'spf',
            'host' => $domain,
            'record_type' => 'TXT',
            'expected' => $mechanisms !== [] ? 'v=spf1 '.implode(' ', $mechanisms).' ~all' : null,
            'note' => $note,
        ];
    }

    /** @return MailDnsRecord */
    private function dkim(string $domain, string $relay, ?string $selector): array
    {
        $note = $relay === ''
            ? 'The engine does not sign mail, so mail sent straight from this host carries no DKIM signature. '
                .'Send through a relay that signs for this domain to get one.'
            : 'The relay signs. Publish the DKIM record its domain authentication page gives you, '
                .'and pass its selector to check it.';

        return [
            'type' => 'dkim',
            // Mail sent straight from this host is not signed, so no selector's key is looked up or asked for.
            'host' => $selector !== null && $relay !== '' ? "{$selector}._domainkey.{$domain}" : null,
            'record_type' => 'TXT',
            'expected' => null,
            'note' => $note,
        ];
    }

    /**
     * @param  list<string>  $hostIps
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private function checkSpf(string $domain, string $relay, array $hostIps): array
    {
        $spf = new SpfCheck($this->resolve);
        $found = $spf->records($domain);
        if ($found === false) {
            return self::outcome('unknown', [], "The TXT lookup for {$domain} failed.");
        }
        if ($found === []) {
            return self::outcome('missing', [], "{$domain} publishes no SPF record.");
        }
        if (count($found) > 1) {
            return self::outcome('wrong', $found, "{$domain} publishes more than one SPF record, which receivers treat as an error. Merge them into one.");
        }

        if ($relay === '') {
            return self::checkDirectSpf($spf, $domain, $hostIps, $found);
        }

        return self::checkRelaySpf($spf, $domain, $relay, $found);
    }

    /**
     * @param  list<string>  $hostIps
     * @param  list<string>  $found
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private static function checkDirectSpf(SpfCheck $spf, string $domain, array $hostIps, array $found): array
    {
        if ($hostIps === []) {
            return self::outcome('unknown', $found, 'This host has no public address on record to check the record against.');
        }
        foreach ($hostIps as $ip) {
            $result = $spf->resultFor($domain, $ip);
            if ($result === 'temperror') {
                return self::outcome('unknown', $found, ucfirst($spf->reason()).'.');
            }
            if ($result !== 'pass') {
                return self::outcome('wrong', $found, "Mail from this host ({$ip}) gets SPF {$result}: {$spf->reason()}.");
            }
        }

        return self::outcome('ok', $found, null);
    }

    /**
     * @param  list<string>  $found
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private static function checkRelaySpf(SpfCheck $spf, string $domain, string $relay, array $found): array
    {
        $include = self::RELAY_SPF_INCLUDES[$relay] ?? null;
        if ($include === null) {
            return self::outcome('unknown', $found, 'The engine cannot tell which servers your SMTP relay sends from; check that its include is in this record.');
        }

        return match ($spf->includes($domain, $include)) {
            true => self::outcome('ok', $found, null),
            false => self::outcome('wrong', $found, $spf->reason() === ''
                ? "The record does not include:{$include}, so mail through the relay fails SPF."
                : "Mail through the relay does not pass SPF: {$spf->reason()}."),
            null => self::outcome('unknown', $found, 'A lookup for one of the records it includes failed.'),
        };
    }

    /**
     * A tag may carry whitespace around its = (RFC 6376 3.2).
     *
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private function checkDkim(?string $host, string $relay): array
    {
        if ($relay === '') {
            return self::outcome('missing', [], 'Mail sent straight from this host is not signed.');
        }
        if ($host === null) {
            return self::outcome('unknown', [], 'No selector given; pass dkim_selector to check the record the relay asked for.');
        }

        $txt = ($this->resolve)($host, DNS_TXT);
        if ($txt === false) {
            return self::outcome('unknown', [], "The TXT lookup for {$host} failed.");
        }
        $found = array_values(array_filter(array_map(SpfCheck::txtValue(...), $txt), 'is_string'));
        if ($found === []) {
            return self::outcome('missing', [], "{$host} publishes no DKIM key.");
        }
        foreach ($found as $value) {
            if (preg_match('/(?:^|;)\s*p\s*=\s*([^;\s]+)/', $value) === 1) {
                return self::outcome('ok', $found, null);
            }
        }

        return self::outcome('wrong', $found, "{$host} has a record but no public key (p= is missing or empty, which revokes the key).");
    }

    /**
     * Receivers fall back to a parent domain's policy (DMARCbis walks the tree), so a record further up covers this one.
     * Without a valid p= (required by RFC 7489 6.3) receivers apply no policy.
     *
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private function checkDmarc(string $domain): array
    {
        $labels = explode('.', $domain);
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));
            $txt = ($this->resolve)('_dmarc.'.$name, DNS_TXT);
            if ($txt === false) {
                return self::outcome('unknown', [], "The TXT lookup for _dmarc.{$name} failed.");
            }
            $found = [];
            foreach ($txt as $rr) {
                $value = SpfCheck::txtValue($rr);
                if ($value !== null && preg_match('/^v=DMARC1\s*(;|$)/i', $value) === 1) {
                    $found[] = $value;
                }
            }
            if ($found === []) {
                continue;
            }
            if (count($found) > 1) {
                return self::outcome('wrong', $found, "_dmarc.{$name} publishes more than one DMARC record, so receivers ignore them all.");
            }
            if (preg_match('/;\s*p\s*=\s*(none|quarantine|reject)\s*(;|$)/i', $found[0]) !== 1) {
                return self::outcome('wrong', $found, "_dmarc.{$name} has no valid policy tag (p=none, quarantine or reject), so receivers apply no DMARC policy.");
            }

            return self::outcome('ok', $found, null);
        }

        return self::outcome('missing', [], "Neither {$domain} nor a parent domain publishes a DMARC record.");
    }

    /**
     * A null MX stays wrong: RFC 7505 asks that a domain which accepts no mail not be used as a sender, and lets
     * receivers refuse mail from one.
     *
     * @param  list<string>  $ownAddresses
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private function checkMx(string $domain, array $ownAddresses): array
    {
        $mx = ($this->resolve)($domain, DNS_MX);
        if ($mx === false) {
            return self::outcome('unknown', [], "The MX lookup for {$domain} failed.");
        }
        $found = [];
        foreach ($mx as $rr) {
            // A null MX (RFC 7505) points at the root, '.', which trimming the final dot would leave empty.
            $target = rtrim((string) ($rr['target'] ?? ''), '.');
            $found[] = ((int) ($rr['pri'] ?? 0)).' '.($target === '' ? '.' : $target);
        }
        if ($found === []) {
            return self::outcome('missing', [], "{$domain} publishes no MX record.");
        }
        if (count($mx) === 1 && rtrim((string) ($mx[0]['target'] ?? ''), '.') === '') {
            return self::outcome('wrong', $found, "{$domain} publishes a null MX: it says it accepts no mail, and receivers may refuse mail from it.");
        }
        $here = $this->targetsAt($mx, $ownAddresses);
        if ($here !== []) {
            return self::outcome('wrong', $found, "The MX of {$domain} names ".implode(', ', $here)
                .', which is this host. This host receives no mail, so replies and bounces to it are lost.');
        }

        return self::outcome('ok', $found, null);
    }

    /**
     * The MX targets whose A or AAAA record names one of $ownAddresses.
     *
     * @param  array<int, array<string, mixed>>  $mx
     * @param  list<string>  $ownAddresses
     * @return list<string>
     */
    private function targetsAt(array $mx, array $ownAddresses): array
    {
        if ($ownAddresses === []) {
            return [];
        }
        $here = [];
        foreach ($mx as $rr) {
            $target = rtrim((string) ($rr['target'] ?? ''), '.');
            if ($target === '' || isset($here[$target])) {
                continue;
            }
            $addresses = [];
            foreach ([[DNS_A, 'ip'], [DNS_AAAA, 'ipv6']] as [$type, $field]) {
                foreach (($this->resolve)($target, $type) ?: [] as $record) {
                    $addresses[] = self::canonicalIp((string) ($record[$field] ?? ''));
                }
            }
            if (array_intersect($addresses, $ownAddresses) !== []) {
                $here[$target] = $target;
            }
        }

        return array_values($here);
    }

    /** One spelling per address, so `2001:DB8:0::1` and `2001:db8::1` compare equal. */
    private static function canonicalIp(string $ip): string
    {
        $packed = @inet_pton($ip);

        return $packed === false ? strtolower($ip) : (string) inet_ntop($packed);
    }

    /**
     * @param  list<string>  $found
     * @return array{status: string, found: list<string>, problem: ?string}
     */
    private static function outcome(string $status, array $found, ?string $problem): array
    {
        return ['status' => $status, 'found' => $found, 'problem' => $problem];
    }
}
