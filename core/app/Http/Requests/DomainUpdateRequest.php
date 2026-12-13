<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\LowercasesInput;
use App\Lib\Domains\HttpsPortsChange;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use App\Models\User;
use App\Rules\RedirectUrl;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class DomainUpdateRequest extends FormRequest
{
    use LowercasesInput;

    public const SSL_IS_FIXED = 'SSL is turned on or off when a domain is added (no_ssl), and an update cannot change it.';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->lowercaseInput('aliases');
    }

    public function rules(): array
    {
        return [
            'document_root' => self::documentRootRules(),
            'redirect_enabled' => 'sometimes|boolean',
            'redirect_url' => self::redirectUrlRules(),
            'force_https_redirect' => 'sometimes|boolean',
            // `list`: a JSON object's values were taken as the new alias list and dropped `www.`.
            'aliases' => 'array|list|nullable|max:'.NewDomain::MAX_ALIASES,
            'aliases.*' => 'string|nullable',
            'main' => 'sometimes|accepted',
            'https_ports' => 'sometimes|array|list|min:1|max:'.HttpsPortsChange::MAX_PORTS,
            'https_ports.*' => 'integer|between:1,65535|distinct',
            'https_port' => 'sometimes|integer|between:1,65535',
            'no_ssl' => 'sometimes|nullable|boolean',
            'ssl_disabled' => 'sometimes|nullable|boolean',
        ];
    }

    /**
     * SSL is set when the domain is added and nothing here changes it, so a `no_ssl` that differs is refused rather
     * than ignored. A value that says what the domain already is still passes, so a client that sends the whole domain
     * back is not refused. An absent or null field says nothing, though filter_var() would read null as false.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $domain = $this->routeDomain();
            if ($domain === null) {
                return;
            }
            foreach (['no_ssl', 'ssl_disabled'] as $field) {
                $sent = $this->input($field);
                $off = $sent === null ? null : filter_var($sent, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($off !== null && $off === $domain->sslEnabled()) {
                    $validator->errors()->add($field, self::SSL_IS_FIXED);
                }
            }
        });
    }

    private function routeDomain(): ?Domain
    {
        $username = $this->route('username');
        $name = $this->route('domain');
        if (! is_string($username) || ! is_string($name)) {
            return null;
        }
        $user = User::findByUsername($username);

        /** @var ?Domain */
        return $user?->domains()->getQuery()->where('domain', rtrim(strtolower($name), '.'))->first();
    }

    /**
     * Concatenated unquoted into the vhost's DocumentRoot under /home/<user>: only a
     * plain path under the account, no URL, no `..` segment, nothing that ends the directive.
     *
     * @return list<string>
     */
    private static function documentRootRules(): array
    {
        return [
            'sometimes',
            'string',
            'max:4096',
            'regex:/^\\/(?:[A-Za-z0-9._~@+,=-]+\\/?)*$/D',
            'not_regex:/(?:^|\\/)\\.\\.(?:\\/|$)/',
        ];
    }

    /**
     * Written verbatim into nginx's `return 301 "<url>"`, where `$` is a variable
     * and a quote or space ends the string.
     *
     * @return list<mixed>
     */
    private static function redirectUrlRules(): array
    {
        return ['url', 'nullable', 'max:2048', new RedirectUrl];
    }
}
