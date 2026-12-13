<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\LowercasesInput;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Lib\Domains\NewDomain;
use App\Rules\DomainName;
use Illuminate\Foundation\Http\FormRequest;

class DomainStoreRequest extends FormRequest
{
    use LowercasesInput;
    use RefusesUnknownFields;
    use ReportsProblems;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // A key the create does not take (`document_root`, a typo) is refused
        // by name, as on the cron-job routes, instead of a 201 for a domain
        // that silently ignored it.
        $this->refuseUnknownFields();
        $this->lowercaseInput('domain', 'parent_domain', 'aliases');
        $this->storeSubdomainTypeAsSub();
    }

    /**
     * The documented enum value is `subdomain`; `sub` is the stored value the
     * rest of the codebase (DomainController, domains:create) switches on.
     */
    private function storeSubdomainTypeAsSub(): void
    {
        if ($this->input('type') === 'subdomain') {
            $this->merge(['type' => 'sub']);
        }
    }

    public function rules(): array
    {
        return [
            'domain' => 'string|required|regex:'.DomainName::REGEX,
            'parent_domain' => 'string|nullable|regex:'.DomainName::REGEX,
            'type' => 'string|required|in:addon,sub',
            'no_ssl' => 'boolean|nullable',
            // `list`: a JSON object's values were taken as the new alias list and dropped `www.`.
            'aliases' => 'array|list|nullable|max:'.NewDomain::MAX_ALIASES,
            'aliases.*' => 'string|nullable',
        ];
    }

    protected function expectations(): array
    {
        $hostname = ['expected' => 'a hostname, lowercase, without scheme or path', 'examples' => ['shop.example.com']];

        return [
            'domain' => $hostname,
            'parent_domain' => $hostname,
            'type' => ['expected' => 'one of: addon, subdomain', 'examples' => ['addon', 'subdomain']],
        ];
    }
}
