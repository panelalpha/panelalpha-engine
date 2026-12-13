<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesMissingProject;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /projects/{project}/domains/{domain}/request-ssl-cert`. A key the order does not take, such as `provider` or
 * `cert`, is refused rather than ignored, so a caller who meant something else does not get a Let's Encrypt order.
 */
class DomainRequestSslCertRequest extends FormRequest
{
    use RefusesMissingProject;
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseMissingProject();
        $this->refuseUnknownFields();
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'staging' => 'boolean|nullable',
            'dry_run' => 'boolean|nullable',
        ];
    }
}
