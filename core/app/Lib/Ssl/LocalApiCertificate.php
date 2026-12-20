<?php

namespace App\Lib\Ssl;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\System;
use App\System\EnginePaths;
use RuntimeException;

/**
 * The engine-internal TLS identity of the API: a CA of the engine's own and a server certificate for {@see NAME}, which
 * core serves on :2011 to a client asking for that name. Projects on this host reach the API by it, pinned to that CA,
 * with the name pinned to their tenant network's gateway, so no change of the public certificate (a new name, an IP
 * certificate, a renewal) ever reaches them.
 */
final class LocalApiCertificate
{
    /** Under `.internal`, which no public DNS answers for. */
    public const NAME = 'engine.panelalpha.internal';

    public const PORT = 2011;

    public const DIRECTORY = 'crt/internal';

    public const CA_CERT = 'ca.cert';

    public const CA_KEY = 'ca.key';

    public const SERVER_CERT = 'server.cert';

    public const SERVER_KEY = 'server.key';

    private const CA_DAYS = 36500;

    private const SERVER_DAYS = 3650;

    private const RENEW_BEFORE_SECONDS = 365 * 86400;

    private const CA_NAME = 'PanelAlpha Engine internal CA';

    private const SERVER_NAME = 'PanelAlpha Engine local API';

    public function __construct(private ?System $system = null) {}

    /** The compose `extra_hosts` entry that points {@see NAME} at the host, as $account reaches it. */
    public static function hostEntryFor(System $system, string $account): ?string
    {
        try {
            $gateway = TenantNetwork::gatewayAddressFor($system->exec(TenantNetwork::accountNetworksArgv($account), [], 30));
        } catch (\Throwable) {
            return null;
        }

        return $gateway === null ? null : self::NAME.':'.$gateway;
    }

    public static function isHostEntry(mixed $entry): bool
    {
        return is_string($entry) && str_starts_with($entry, self::NAME.':');
    }

    /**
     * Where projects on this host reach the API, and the CA they pin; null while the certificate is missing or broken,
     * and they keep the public address.
     *
     * @return null|array{url: string, ca: string}
     */
    public function endpoint(): ?array
    {
        $ca = $this->read(self::CA_CERT);
        $server = $this->read(self::SERVER_CERT);
        if ($ca === null || $server === null || ! self::issuedBy($server, $ca) || self::name($server) !== self::NAME) {
            return null;
        }

        return ['url' => 'https://'.self::NAME.':'.self::PORT.'/api', 'ca' => $ca];
    }

    /** @return array{0: string, 1: string} the CA's certificate and key */
    public static function issueAuthority(): array
    {
        $key = self::newKey();

        return [self::sign(self::request(self::CA_NAME, $key), null, $key, self::CA_DAYS, 'ca'), self::exportKey($key)];
    }

    /** @return array{0: string, 1: string} the server certificate for {@see NAME} and its key */
    public static function issueServer(string $caCert, string $caKey): array
    {
        $key = self::newKey();
        $signer = openssl_pkey_get_private($caKey);
        if ($signer === false) {
            throw new RuntimeException('The engine-internal CA key cannot be read.');
        }

        return [self::sign(self::request(self::SERVER_NAME, $key), $caCert, $signer, self::SERVER_DAYS, 'server'), self::exportKey($key)];
    }

    /** Whether $server is in date for another year, issued by $ca and for {@see NAME} alone. */
    public static function serves(string $server, string $ca, ?int $now = null): bool
    {
        $facts = @openssl_x509_parse($server);

        return is_array($facts)
            && (int) ($facts['validTo_time_t'] ?? 0) > ($now ?? time()) + self::RENEW_BEFORE_SECONDS
            && self::issuedBy($server, $ca)
            && self::name($server) === self::NAME;
    }

    /** Whether $ca is a certificate whose key is $key. */
    public static function pairs(string $ca, string $key): bool
    {
        return @openssl_x509_check_private_key($ca, $key) === true;
    }

    public static function issuedBy(string $server, string $ca): bool
    {
        $public = @openssl_pkey_get_public($ca);

        return $public !== false && @openssl_x509_verify($server, $public) === 1;
    }

    /** The one name in the certificate's subjectAltName, or null. */
    public static function name(string $server): ?string
    {
        $facts = @openssl_x509_parse($server);
        $names = is_array($facts) ? array_map('trim', explode(',', (string) ($facts['extensions']['subjectAltName'] ?? ''))) : [];

        return count($names) === 1 && str_starts_with($names[0], 'DNS:') ? substr($names[0], 4) : null;
    }

    private function read(string $file): ?string
    {
        $system = $this->system ?? app(System::class);
        $path = EnginePaths::ENGINE_DIR.'/'.self::DIRECTORY.'/'.$file;
        try {
            $fs = $system->filesystem();

            return $fs->fileExists($path) ? $fs->fileGetContents($path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('Could not make a key for the engine-internal certificate.');
        }

        return $key;
    }

    private static function request(string $name, \OpenSSLAsymmetricKey $key): \OpenSSLCertificateSigningRequest
    {
        $config = self::config();
        try {
            $csr = openssl_csr_new(['commonName' => $name], $key, self::options($config, null));
            if (! $csr instanceof \OpenSSLCertificateSigningRequest) {
                throw new RuntimeException('Could not make a request for the engine-internal certificate.');
            }

            return $csr;
        } finally {
            @unlink($config);
        }
    }

    private static function sign(
        \OpenSSLCertificateSigningRequest $csr,
        ?string $caCert,
        \OpenSSLAsymmetricKey $signer,
        int $days,
        string $section,
    ): string {
        $config = self::config();
        try {
            $cert = openssl_csr_sign($csr, $caCert, $signer, $days, self::options($config, $section), random_int(1, PHP_INT_MAX));
            if ($cert === false || ! openssl_x509_export($cert, $pem)) {
                throw new RuntimeException('Could not sign the engine-internal certificate.');
            }

            return $pem;
        } finally {
            @unlink($config);
        }
    }

    /** @return array<string, string> */
    private static function options(?string $config, ?string $section): array
    {
        $options = ['digest_alg' => 'sha256'];
        if ($config !== null) {
            $options['config'] = $config;
        }
        if ($section !== null) {
            $options['x509_extensions'] = $section;
        }

        return $options;
    }

    private static function config(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pa-local-api-');
        file_put_contents($path, implode("\n", [
            '[req]',
            'distinguished_name = dn',
            '[dn]',
            '[ca]',
            'basicConstraints = critical, CA:TRUE, pathlen:0',
            'keyUsage = critical, keyCertSign, cRLSign',
            'subjectKeyIdentifier = hash',
            '[server]',
            'basicConstraints = critical, CA:FALSE',
            'keyUsage = critical, digitalSignature',
            'extendedKeyUsage = serverAuth',
            'subjectKeyIdentifier = hash',
            'authorityKeyIdentifier = keyid',
            'subjectAltName = DNS:'.self::NAME,
            '',
        ]));

        return $path;
    }

    private static function exportKey(\OpenSSLAsymmetricKey $key): string
    {
        if (! openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('Could not export the engine-internal key.');
        }

        return $pem;
    }
}
