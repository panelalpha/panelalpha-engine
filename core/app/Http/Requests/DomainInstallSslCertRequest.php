<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Lib\Ssl\CertificateFacts;
use App\Lib\Ssl\CertificateStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Validator;

class DomainInstallSslCertRequest extends FormRequest
{
    use ResolvesVaultFields;

    /**
     * The most the certificate and its CA bundle may come to as the TLS Certificate message carries them (each
     * certificate's DER plus its 3-byte length). A message larger than one 16 KB TLS record is refused by clients
     * with small handshake buffers, and past OpenSSL's 100 KB default every client fails with "excessive message
     * size" and sees no certificate at all; a real chain (a leaf and two or three intermediates) is 4 to 8 KB.
     */
    public const int MAX_CHAIN_BYTES = 16384;

    /**
     * The most characters a field may carry: a chain at {@see MAX_CHAIN_BYTES} is about 22 KB as PEM, a key under 7 KB,
     * so this leaves room for comment lines and never cuts a real one. Text around the PEM blocks is stored and read
     * back as sent, so it needs a cap.
     */
    public const int MAX_FIELD_CHARACTERS = 65536;

    /**
     * The smallest keys the webserver's OpenSSL loads at its default security level (2): it refuses a certificate
     * with a smaller one ("ee key too small", "ca key too small") and with it the whole configuration, so no site's
     * change is served any more. EC keys are counted in curve bits.
     */
    private const int MIN_RSA_BITS = 2048;

    private const int MIN_EC_BITS = 224;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['key']);
        $this->merge(array_map(self::withoutIndentation(...), array_filter(
            $this->only(['cert', 'key', 'ca']),
            is_string(...),
        )));
    }

    /**
     * A PEM pasted out of a document, an e-mail or a YAML block comes indented, and OpenSSL reads no block whose lines
     * do not start at the margin, so a matching key would be refused as "Invalid certificate/key". The spaces
     * around each line carry nothing in PEM, so they go before anything reads it.
     */
    private static function withoutIndentation(string $pem): string
    {
        return trim((string) preg_replace('/^[ \t]+|[ \t]+$/m', '', $pem));
    }

    /**
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules()
    {
        return [
            'cert' => 'string|required|max:'.self::MAX_FIELD_CHARACTERS,
            'key' => 'string|required|max:'.self::MAX_FIELD_CHARACTERS,
            'ca' => 'string|nullable|max:'.self::MAX_FIELD_CHARACTERS,
        ];
    }

    /** The domain a console install is for; a request has it in its route. */
    private ?string $servedName = null;

    /**
     * What is wrong with a certificate for this domain, by the same checks a request gets.
     *
     * @return list<string>
     */
    public static function problems(string $domain, string $cert, string $key): array
    {
        $request = self::create('/', 'PUT', ['cert' => $cert, 'key' => $key]);
        $request->servedName = $domain;
        $validator = ValidatorFactory::make($request->all(), $request->rules());
        foreach ($request->after() as $check) {
            $validator->after($check);
        }

        return array_values($validator->errors()->all());
    }

    /** A certificate the served name would fail verification on is refused before it replaces a working one. */
    public function after(): array
    {
        return [$this->checkCertificate(...), $this->checkStrength(...), $this->checkChain(...)];
    }

    private function checkCertificate(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        if (self::isEncryptedKey((string) $this->input('key'))) {
            $validator->errors()->add('key', 'The private key is encrypted, and the webserver cannot load a key that needs a passphrase. Send it decrypted, for example from `openssl pkey -in encrypted.key -out plain.key`.');

            return;
        }

        $cert = (string) $this->input('cert');
        if (! self::onlyReadableCertificates($cert)) {
            // Only the first block is checked below; the webserver loads every one, and one it cannot read stops it
            // loading its whole configuration, so no site's change applies any more.
            $validator->errors()->add('cert', 'The certificate holds a PEM block that is not a readable certificate');

            return;
        }
        if (openssl_x509_check_private_key($cert, (string) $this->input('key')) === false) {
            $validator->errors()->add('cert', 'Invalid certificate/key');

            return;
        }

        $facts = CertificateFacts::fromPem($cert) ?? [];
        $outOfDate = self::outOfDate($facts['not_before'] ?? null, $facts['not_after'] ?? null, now()->getTimestamp());
        if ($outOfDate !== null) {
            $validator->errors()->add('cert', $outOfDate);
        }

        $domain = $this->servedName ?? (string) $this->route('domain');
        if (! self::hasSubjectAltNames($cert)) {
            $validator->errors()->add('cert', self::withoutSubjectAltNames((string) ($facts['common_name'] ?? ''), $domain));

            return;
        }
        $names = $facts['domains'] ?? [];
        if (! CertificateStatus::covers($names, $domain)) {
            $validator->errors()->add('cert', self::mismatch($names, $domain));
        }
    }

    /**
     * A PKCS#8 `ENCRYPTED PRIVATE KEY` block, or a traditional PEM key with an encryption header. PHP reads one with an
     * empty passphrase, but the webserver asks for the passphrase and `nginx -t` fails.
     */
    private static function isEncryptedKey(string $key): bool
    {
        return preg_match('/-----BEGIN ENCRYPTED PRIVATE KEY-----|^Proc-Type:\s*4,ENCRYPTED/m', $key) === 1;
    }

    /** Browsers read a certificate's names from its subjectAltName alone and refuse one that names a host only in its common name. */
    private static function hasSubjectAltNames(string $pem): bool
    {
        $parsed = @openssl_x509_parse($pem);
        $altNames = is_array($parsed) ? ($parsed['extensions']['subjectAltName'] ?? null) : null;

        return is_string($altNames) && preg_match('/(^|,)\s*(DNS|IP Address):\s*\S/', $altNames) === 1;
    }

    private static function withoutSubjectAltNames(string $commonName, string $domain): string
    {
        return $commonName === ''
            ? "The certificate names no domain, so it does not cover {$domain}"
            : "The certificate names {$commonName} only as its common name and has no subjectAltName, which browsers require, so it does not cover {$domain}";
    }

    /**
     * A key or signature the webserver's OpenSSL refuses to load is refused here, before the files are written: once
     * written, `nginx -t` fails at it for every site on the host.
     */
    private function checkStrength(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $weakness = self::weakness((string) $this->input('cert'));
        if ($weakness !== null) {
            $validator->errors()->add('cert', 'The certificate '.$weakness);

            return;
        }

        foreach (self::certificateBlocks((string) $this->input('ca')) as $block) {
            $weakness = self::weakness($block);
            if ($weakness !== null) {
                $name = (CertificateFacts::fromPem($block) ?? [])['common_name'] ?? '';
                $validator->errors()->add('ca', 'The CA bundle\'s certificate'.($name === '' ? '' : " {$name}").' '.$weakness);

                return;
            }
        }
    }

    /**
     * Why the webserver would refuse to load this certificate: a key below its minimum size, or a signature made with
     * MD5 or SHA-1 (not checked on a self-signed certificate, as OpenSSL does not check it there). Null when it loads.
     */
    public static function weakness(string $pem): ?string
    {
        $key = @openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (is_array($details)) {
            $bits = (int) ($details['bits'] ?? 0);
            $type = $details['type'] ?? null;
            if (in_array($type, [OPENSSL_KEYTYPE_RSA, OPENSSL_KEYTYPE_DSA, OPENSSL_KEYTYPE_DH], true) && $bits < self::MIN_RSA_BITS) {
                return sprintf('has a %d-bit %s key; the webserver refuses keys under %d bits', $bits, self::keyTypeName($type), self::MIN_RSA_BITS);
            }
            if ($type === OPENSSL_KEYTYPE_EC && $bits < self::MIN_EC_BITS) {
                return sprintf('has a %d-bit EC key; the webserver refuses EC keys under %d bits', $bits, self::MIN_EC_BITS);
            }
        }

        if (self::isSelfIssued($pem)) {
            return null;
        }
        $parsed = @openssl_x509_parse($pem);
        // signatureTypeSN is RSA-SHA1, ecdsa-with-SHA1, RSA-MD5 and the like.
        $signature = is_array($parsed) ? strtolower((string) ($parsed['signatureTypeSN'] ?? '')) : '';
        if (preg_match('/\b(md2|md4|md5|sha1)\b/', $signature, $match) === 1) {
            $digest = strtoupper($match[1]);

            return sprintf('is signed with %s; the webserver refuses MD5 and SHA-1 signatures', $digest === 'SHA1' ? 'SHA-1' : $digest);
        }

        return null;
    }

    private static function keyTypeName(int $type): string
    {
        return match ($type) {
            OPENSSL_KEYTYPE_DSA => 'DSA',
            OPENSSL_KEYTYPE_DH => 'DH',
            default => 'RSA',
        };
    }

    /**
     * Every browser refuses a certificate outside its validity window, so serving one breaks the site as surely as a
     * wrong name does, and the site loses the certificate it had.
     */
    private static function outOfDate(?int $notBefore, ?int $notAfter, int $now, string $subject = 'The certificate'): ?string
    {
        if ($notBefore === null || $notAfter === null) {
            return "{$subject}'s validity dates cannot be read";
        }

        $window = "{$subject} is valid from ".self::utc($notBefore).' to '.self::utc($notAfter);
        if ($now > $notAfter) {
            return "{$window}, so it expired on ".self::utc($notAfter);
        }
        if ($now < $notBefore) {
            return "{$window}, so it is not valid until ".self::utc($notBefore);
        }

        return null;
    }

    /**
     * The bundle is served after the certificate as is: a block that is not a certificate stops the webserver loading
     * the file, and a bundle without the certificate's issuer leaves clients with a chain they cannot build.
     */
    private function checkChain(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $cert = (string) $this->input('cert');
        $ca = trim((string) $this->input('ca'));
        if ($ca === '') {
            // A chain sent in the certificate field is served as one too.
            if ($this->checkChainSize($validator, 'cert', self::certificateBlocks($cert))) {
                $this->checkBundleDates($validator, 'cert', array_slice(self::certificateBlocks($cert), 1));
            }

            return;
        }

        // Bundles often carry a vendor's comment lines between the blocks; webservers skip those, so only the blocks count.
        $blocks = self::certificateBlocks($ca);
        if ($blocks === [] || ! self::onlyReadableCertificates($ca)) {
            $validator->errors()->add('ca', 'The CA bundle is not a list of readable PEM certificates');

            return;
        }

        if (! $this->checkChainSize($validator, 'ca', [...self::certificateBlocks($cert), ...$blocks])) {
            return;
        }
        if (! $this->checkBundleDates($validator, 'ca', $blocks)) {
            return;
        }

        if (self::isSelfIssued($cert)) {
            return;
        }
        foreach (self::certificateBlocks($cert.PHP_EOL.$ca) as $candidate) {
            if (@openssl_x509_verify($cert, $candidate) === 1) {
                return;
            }
        }

        $issuer = (CertificateFacts::fromPem($cert) ?? [])['issuer_common_name'] ?? '';
        $validator->errors()->add('ca', $issuer === ''
            ? 'The CA bundle does not hold the certificate that signed this certificate'
            : "The CA bundle does not hold {$issuer}, which signed this certificate");
    }

    /**
     * Every client checks the dates of each certificate in the chain it builds, not only the leaf's: an intermediate
     * that has expired fails the handshake as surely as an expired leaf, and was installed and reported as installed.
     * The first one outside its window is refused on $field, named.
     *
     * @param  list<string>  $blocks
     */
    private function checkBundleDates(Validator $validator, string $field, array $blocks): bool
    {
        foreach ($blocks as $block) {
            $facts = CertificateFacts::fromPem($block) ?? [];
            $name = (string) ($facts['common_name'] ?? '');
            $subject = 'The CA bundle\'s certificate'.($name === '' ? '' : " {$name}");
            $outOfDate = self::outOfDate($facts['not_before'] ?? null, $facts['not_after'] ?? null, now()->getTimestamp(), $subject);
            if ($outOfDate !== null) {
                $validator->errors()->add($field, $outOfDate);

                return false;
            }
        }

        return true;
    }

    /**
     * Whether the certificates served together fit the limit; when they do not, the refusal goes on $field.
     *
     * @param  list<string>  $blocks
     */
    private function checkChainSize(Validator $validator, string $field, array $blocks): bool
    {
        $size = self::chainBytes($blocks);
        if ($size <= self::MAX_CHAIN_BYTES) {
            return true;
        }
        $validator->errors()->add($field, sprintf(
            'The certificate and its CA bundle come to %d bytes (%d certificates); the limit is %d, as TLS clients refuse a longer '
            .'chain and the site would serve no certificate. Send only the intermediates that sign this certificate.',
            $size,
            count($blocks),
            self::MAX_CHAIN_BYTES,
        ));

        return false;
    }

    /** Every PEM block is a complete certificate OpenSSL can read: no other block type, no block left open. */
    private static function onlyReadableCertificates(string $pem): bool
    {
        $blocks = self::certificateBlocks($pem);
        if (substr_count($pem, '-----BEGIN ') !== count($blocks)) {
            return false;
        }
        foreach ($blocks as $block) {
            if (@openssl_x509_read($block) === false) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function certificateBlocks(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $matches);

        return $matches[0];
    }

    /**
     * The Certificate handshake message's list: each block's DER and a 3-byte length.
     *
     * @param  list<string>  $blocks
     */
    private static function chainBytes(array $blocks): int
    {
        $bytes = 0;
        foreach ($blocks as $block) {
            $body = preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $block) ?? '';
            $bytes += strlen((string) base64_decode($body)) + 3;
        }

        return $bytes;
    }

    private static function isSelfIssued(string $cert): bool
    {
        $parsed = @openssl_x509_parse($cert);

        return is_array($parsed) && ($parsed['subject'] ?? null) === ($parsed['issuer'] ?? null);
    }

    private static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp).' UTC';
    }

    /** @param  list<string>  $names */
    private static function mismatch(array $names, string $domain): string
    {
        return $names === []
            ? "The certificate names no domain, so it does not cover {$domain}"
            : 'The certificate is for '.implode(', ', $names).", which does not cover {$domain}";
    }
}
