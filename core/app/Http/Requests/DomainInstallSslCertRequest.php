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
        return [$this->checkCertificate(...)];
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

        $domain = (string) $this->route('domain');
        $names = CertificateFacts::fromPem($cert)['domains'] ?? [];
        if (! CertificateStatus::covers($names, $domain)) {
            $validator->errors()->add('cert', self::mismatch($names, $domain));
        }
    }

    /** @param  list<string>  $names */
    private static function mismatch(array $names, string $domain): string
    {
        return $names === []
            ? "The certificate names no domain, so it does not cover {$domain}"
            : 'The certificate is for '.implode(', ', $names).", which does not cover {$domain}";
    }
}
