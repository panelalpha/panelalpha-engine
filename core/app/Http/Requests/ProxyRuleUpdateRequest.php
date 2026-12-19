<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\BlanksAsRestSendsThem;
use App\Rules\UpstreamHost;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProxyRuleUpdateRequest extends FormRequest
{
    use BlanksAsRestSendsThem;

    public function authorize(): bool
    {
        return true;
    }

    /** A blank upstream_host must be null, which keeps the rule's own; as `""` it would be stored and rendered. */
    protected function prepareForValidation(): void
    {
        $this->blanksAsRestSendsThem('upstream_host', 'upstream_protocol');
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'upstream_host' => ['nullable', 'string', new UpstreamHost],
            'upstream_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'upstream_protocol' => ['nullable', Rule::in(['http', 'https'])],
            'enabled' => ['nullable', 'boolean'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
