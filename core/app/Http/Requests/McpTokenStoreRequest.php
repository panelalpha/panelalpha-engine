<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ValidatesTokenLists;
use App\Rules\TokenLifetime;
use App\Rules\TokenName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class McpTokenStoreRequest extends FormRequest
{
    use RefusesUnknownFields;
    use ValidatesTokenLists;

    /** A misspelt `projects` or `commands` would otherwise mint a token that reaches everything. */
    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => TokenName::rules(),
            'expires_in' => ['sometimes', 'nullable', 'string', 'max:16', new TokenLifetime],
            'projects' => ['sometimes', 'array', 'max:'.self::MAX_PROJECTS],
            'commands' => self::commandsListRules('sometimes'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [$this->checkProjects(...), $this->checkCommands(...)];
    }

    public function messages(): array
    {
        return [
            'commands.min' => 'A token limited to no command could call nothing; leave `commands` out for every command.',
        ];
    }

    /** @return list<string>|null the commands the token may call, null for every one the engine offers */
    public function commands(): ?array
    {
        $commands = $this->validated('commands');

        return is_array($commands) ? array_values($commands) : null;
    }
}
