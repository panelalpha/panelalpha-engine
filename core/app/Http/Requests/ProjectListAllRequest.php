<?php

namespace App\Http\Requests;

use App\Auth\TokenAbilities;
use App\Http\Responses\Refusal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** The full project list. Only a token with no route or project limit may ask for the system projects in it. */
class ProjectListAllRequest extends FormRequest
{
    public const NEEDS_FULL_TOKEN = 'include_system_needs_full_token';

    public function authorize(): bool
    {
        return ! $this->includesSystem() || TokenAbilities::forCurrentRequest()->isUnrestricted();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'include_system' => ['sometimes', 'in:0,1,true,false'],
        ];
    }

    public function includesSystem(): bool
    {
        return $this->boolean('include_system');
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(Refusal::json(
            403,
            'include_system',
            self::NEEDS_FULL_TOKEN,
            'This token is limited to part of the API or to some projects, so it may not list the system projects.',
            null
        ));
    }
}
