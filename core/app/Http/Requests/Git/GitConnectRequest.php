<?php

namespace App\Http\Requests\Git;

use App\Http\Requests\Concerns\ChecksGitRefName;
use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Lib\Deploy\Source\GitRepoInput;
use App\Models\SecretVaultEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class GitConnectRequest extends FormRequest
{
    use ChecksGitRefName;
    use ResolvesVaultFields;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['token'], ['token' => SecretVaultEntry::GIT_TOKEN_FIELD_TYPES]);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'path' => 'nullable|string',
            'repo_url' => self::repoUrlRules(),
            'branch' => 'required_unless:repair,true|string',
            'token' => 'nullable|string',
            'auth_type' => 'nullable|in:pat',
            'repair' => 'nullable|boolean',
        ];
    }

    /**
     * An SSH remote is not a URL to Laravel; GitActions decides whether this project can use one. A value that is not
     * a string goes to the `url` rule, which refuses it, so an array is never cast.
     *
     * @return list<mixed>
     */
    private static function repoUrlRules(): array
    {
        return [
            'required_unless:repair,true',
            Rule::when(
                static function (Fluent $input): bool {
                    $repoUrl = $input->get('repo_url');

                    return ! is_string($repoUrl) || ! GitRepoInput::isSsh($repoUrl);
                },
                ['url'],
                ['string', 'max:'.GitRepoInput::MAX_LENGTH],
            ),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->checkGitRefName($validator, 'branch');
        $validator->after(static function (Validator $validator): void {
            $repoUrl = $validator->getData()['repo_url'] ?? null;
            if (is_string($repoUrl) && GitRepoInput::embedsCredentials($repoUrl)) {
                $validator->errors()->add('repo_url', GitRepoInput::EMBEDDED_CREDENTIALS);
            }
        });
    }
}
