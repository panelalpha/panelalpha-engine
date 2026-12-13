<?php

namespace App\Lib\Ssl;

use App\Lib\Domains\HttpsPorts;
use App\Lib\Http\OutboundUrl;
use App\Models\Domain;
use App\System\Project\PhpHosting\WordPress\Migration\DestinationProbe;

/**
 * The certificate a domain really serves, not the file on disk: a TLS handshake with it as SNI on its main HTTPS port at
 * its DNS address (`public`, what a visitor gets) and at this project's webserver (`engine`). `status` is the visitor's
 * verdict, or why there was none.
 *
 * @see CertificateStatus
 */
final class SslCheck
{
    /** The domain has no A or AAAA record. */
    public const NOT_RESOLVING = 'not_resolving';

    /** DNS points at an address core must not contact, such as a private range not this host's. */
    public const REFUSED_ADDRESS = 'refused_address';

    /** Nothing completed a TLS handshake at the resolved address. */
    public const UNREACHABLE = 'unreachable';

    /**
     * How many checks run at once on the engine, across every caller: each holds a PHP-FPM worker of the pool the REST
     * API and MCP share for up to two handshakes of {@see TlsHandshake::TIMEOUT_SECONDS}.
     */
    public const CONCURRENT_CHECKS = 4;

    /** The domain was added without SSL: it has no HTTPS site, so nothing is probed. */
    public const SSL_DISABLED = 'ssl_disabled';

    public function __construct(
        private readonly TlsHandshake $handshake = new TlsHandshake,
        private readonly ?int $now = null,
    ) {}

    /**
     * The check of the project domain with exactly this name; null when no project has it.
     *
     * @return ?array<string, mixed>
     */
    public function forDomainName(string $name): ?array
    {
        $model = Domain::where('domain', $name)->first();

        return $model === null ? null : $this->forDomain($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function forDomain(Domain $model): array
    {
        $addresses = $model->user?->getIpAddresses() ?? ['ipv4' => [], 'ipv6' => []];
        $expected = array_values(array_merge($addresses['ipv4'], $addresses['ipv6']));
        if (! $model->sslEnabled()) {
            return $this->sslDisabled($model->domain, $expected);
        }

        return $this->check(
            $model->domain,
            $expected,
            DestinationProbe::engineAddress($model->domain),
            self::installedCertificate($model),
            HttpsPorts::main($model),
        );
    }

    /**
     * @param  list<string>  $expected  the public addresses the domain should resolve to
     * @param  ?string  $engineAddress  the address this project's webserver listens on
     * @param  ?string  $installedPem  the certificate on disk for the domain
     * @param  int  $port  the port the domain answers HTTPS on, which need not be 443
     * @return array<string, mixed>
     */
    public function check(string $domain, array $expected, ?string $engineAddress, ?string $installedPem, int $port = HttpsPorts::DEFAULT): array
    {
        $resolved = OutboundUrl::resolve($domain);
        $public = $resolved === [] ? null : $this->publicProbe($domain, $resolved[0], $expected, $port);
        $engine = $engineAddress === null ? null : $this->engineProbe($domain, $engineAddress, $installedPem, $port);

        return [
            'domain' => $domain,
            'status' => self::status($public),
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now()),
            ...self::summary($public['certificate'] ?? null),
            'dns' => [
                'addresses' => $resolved,
                'expected' => $expected,
                'points_here' => $resolved !== [] && array_diff($resolved, $expected) === [],
            ],
            'public' => $public,
            'engine' => $engine,
        ];
    }

    /**
     * A domain without SSL has no site on 443; a probe there would only meet the host's default certificate.
     *
     * @param  list<string>  $expected
     * @return array<string, mixed>
     */
    private function sslDisabled(string $domain, array $expected): array
    {
        return [
            'domain' => $domain,
            'status' => self::SSL_DISABLED,
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now()),
            ...self::summary(null),
            'dns' => [
                'addresses' => [],
                'expected' => $expected,
                'points_here' => false,
            ],
            'public' => null,
            'engine' => null,
        ];
    }

    /**
     * @param  list<string>  $expected
     * @return array<string, mixed>
     */
    private function publicProbe(string $domain, string $address, array $expected, int $port): array
    {
        if (! in_array($address, $expected, true) && OutboundUrl::refusesAddress($address)) {
            return self::refused($address);
        }

        return $this->probe($domain, $address, $port);
    }

    /**
     * @return array<string, mixed>
     */
    private function engineProbe(string $domain, string $address, ?string $installedPem, int $port): array
    {
        $probe = $this->probe($domain, $address, $port);
        $served = $probe['certificate']['fingerprint_sha256'] ?? null;

        return $probe + [
            'serves_installed' => $served === null || $installedPem === null
                ? null
                : $served === self::fingerprint($installedPem),
        ];
    }

    /**
     * @return array{address: string, answered: bool, refused: bool, error: ?string, certificate: ?array<string, mixed>}
     */
    private function probe(string $domain, string $address, int $port): array
    {
        $presented = $this->handshake->presented($address, $domain, $port);

        return [
            'address' => $address,
            'answered' => $presented['leaf'] !== null,
            'refused' => false,
            'error' => $presented['error'],
            'certificate' => $presented['leaf'] === null
                ? null
                : $this->certificate($presented['leaf'], $presented['intermediates'], $domain),
        ];
    }

    /**
     * @param  list<string>  $intermediates
     * @return array<string, mixed>
     */
    private function certificate(string $leaf, array $intermediates, string $domain): array
    {
        $facts = CertificateFacts::fromPem($leaf, $intermediates === [] ? null : implode(PHP_EOL, $intermediates));
        if ($facts === null) {
            return ['status' => CertificateStatus::UNREADABLE, 'fingerprint_sha256' => self::fingerprint($leaf)];
        }

        $details = CertificateDetails::of($leaf);

        return CertificateStatus::of($facts, $domain, $this->now()) + [
            'common_name' => $facts['common_name'],
            'names' => $facts['domains'],
            'signer' => $details['signer'] ?? null,
            'serial_number' => $details['serial_number'] ?? null,
            'signature_algorithm' => $details['signature_algorithm'] ?? null,
            'key' => $details['key'] ?? null,
            'fingerprint_sha256' => self::fingerprint($leaf),
            'chain' => array_map(self::chainLink(...), $intermediates),
        ];
    }

    /**
     * The certificates the server sent after the leaf, in its order.
     *
     * @return array{subject: ?array<string, ?string>, signer: ?array<string, ?string>, expires_at: ?string}
     */
    private static function chainLink(string $pem): array
    {
        $details = CertificateDetails::of($pem);

        return [
            'subject' => $details['subject'] ?? null,
            'signer' => $details['signer'] ?? null,
            'expires_at' => $details['expires_at'] ?? null,
        ];
    }

    /**
     * Expiry and signer of what a visitor gets, lifted to the top so a caller need not dig for them.
     *
     * @param  ?array<string, mixed>  $certificate
     * @return array{issuer: ?string, signer: mixed, valid_from: ?string, expires_at: ?string, days_remaining: ?int}
     */
    private static function summary(?array $certificate): array
    {
        return [
            'issuer' => $certificate['issuer'] ?? null,
            'signer' => $certificate['signer'] ?? null,
            'valid_from' => $certificate['valid_from'] ?? null,
            'expires_at' => $certificate['expires_at'] ?? null,
            'days_remaining' => $certificate['days_remaining'] ?? null,
        ];
    }

    /**
     * @return array{address: string, answered: bool, refused: bool, error: string, certificate: null}
     */
    private static function refused(string $address): array
    {
        return [
            'address' => $address,
            'answered' => false,
            'refused' => true,
            'error' => "The domain resolves to {$address}, an address the engine does not contact.",
            'certificate' => null,
        ];
    }

    /**
     * @param  ?array<string, mixed>  $public
     */
    private static function status(?array $public): string
    {
        if ($public === null) {
            return self::NOT_RESOLVING;
        }
        if ($public['refused']) {
            return self::REFUSED_ADDRESS;
        }
        if (! $public['answered']) {
            return self::UNREACHABLE;
        }

        return (string) ($public['certificate']['status'] ?? CertificateStatus::UNREADABLE);
    }

    private static function installedCertificate(Domain $model): ?string
    {
        $hosted = $model->projectDomain();
        if (! $hosted->hasSslCertificate()) {
            return null;
        }

        $pem = (string) ($hosted->getSslCertificateInfo()['certificate'] ?? '');

        return trim($pem) === '' ? null : $pem;
    }

    private static function fingerprint(string $pem): ?string
    {
        $fingerprint = @openssl_x509_fingerprint($pem, 'sha256');

        return is_string($fingerprint) ? $fingerprint : null;
    }

    private function now(): int
    {
        return $this->now ?? time();
    }
}
