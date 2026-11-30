<?php

namespace App\Http\Requests;

use App\Models\WordpressMigration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Resume body: the wp-admin password again, required once
 * {@see WordpressMigration::expireIdleSecrets} has cleared it.
 */
class WordpressMigrationResumeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $missing = $this->migration()?->missingSourceSecret();

        return [
            'password' => [Rule::requiredIf($missing === 'password'), 'nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $cleared = 'was cleared after '.WordpressMigration::SECRETS_KEPT_DAYS.' days without activity';

        return [
            'password.required' => "The wp-admin password {$cleared}: send it again as password.",
        ];
    }

    /** The wp-admin password the body gives, if any. */
    public function wpAdminPassword(): ?string
    {
        $secret = $this->validated('password');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    private function migration(): ?WordpressMigration
    {
        return WordpressMigration::query()->find((int) $this->route('id'));
    }
}
