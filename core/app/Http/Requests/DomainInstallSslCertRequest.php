<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Lib\Ssl\CertificateFacts;
use App\Lib\Ssl\CertificateStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DomainInstallSslCertRequest extends FormRequest
{
    use ResolvesVaultFields;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['key']);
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
            'cert' => 'string|required',
            'key' => 'string|required',
            'ca' => 'string|nullable',
        ];
    }

    /** A certificate the served name would fail verification on is refused before it replaces a working one. */
    public function after(): array
    {
        return [$this->checkCertificate(...), $this->checkChain(...)];
    }

    private function checkCertificate(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $cert = (string) $this->input('cert');
        if (openssl_x509_check_private_key($cert, (string) $this->input('key')) === false) {
            $validator->errors()->add('cert', 'Invalid certificate/key');

            return;
        }

        $facts = CertificateFacts::fromPem($cert) ?? [];
        $outOfDate = self::outOfDate($facts['not_before'] ?? null, $facts['not_after'] ?? null, now()->getTimestamp());
        if ($outOfDate !== null) {
            $validator->errors()->add('cert', $outOfDate);
        }

        $domain = (string) $this->route('domain');
        $names = $facts['domains'] ?? [];
        if (! CertificateStatus::covers($names, $domain)) {
            $validator->errors()->add('cert', self::mismatch($names, $domain));
        }
    }

    /**
     * Every browser refuses a certificate outside its validity window, so serving one breaks the site as surely as a
     * wrong name does, and the site loses the certificate it had.
     */
    private static function outOfDate(?int $notBefore, ?int $notAfter, int $now): ?string
    {
        if ($notBefore === null || $notAfter === null) {
            return 'The certificate\'s validity dates cannot be read';
        }

        $window = 'The certificate is valid from '.self::utc($notBefore).' to '.self::utc($notAfter);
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

        $ca = trim((string) $this->input('ca'));
        if ($ca === '') {
            return;
        }

        // Bundles often carry a vendor's comment lines between the blocks; webservers skip those, so only the blocks count.
        $blocks = self::certificateBlocks($ca);
        $unreadable = array_filter($blocks, static fn (string $block): bool => @openssl_x509_read($block) === false);
        if ($blocks === [] || $unreadable !== []) {
            $validator->errors()->add('ca', 'The CA bundle is not a list of readable PEM certificates');

            return;
        }

        $cert = (string) $this->input('cert');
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

    /** @return list<string> */
    private static function certificateBlocks(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $matches);

        return $matches[0];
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
