<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesTokenLists;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class McpTokenCommandsRequest extends FormRequest
{
    use ValidatesTokenLists;

    public function rules(): array
    {
        return [
            'commands' => self::commandsListRules('present'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [$this->checkCommands(...)];
    }

    public function messages(): array
    {
        return [
            'commands.min' => 'A token limited to no command is not a limit the engine can store; revoke the token to stop it.',
        ];
    }

    /** @return list<string>|null the commands the token may call, null for every one the engine offers */
    public function commands(): ?array
    {
        $commands = $this->validated('commands');

        return $commands === null ? null : array_values($commands);
    }
}
