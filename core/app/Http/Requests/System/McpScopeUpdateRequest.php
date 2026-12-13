<?php

namespace App\Http\Requests\System;

use App\Http\Requests\Concerns\ChangesSettings;
use App\Mcp\McpScopeSettings;
use App\Mcp\ToolPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class McpScopeUpdateRequest extends FormRequest
{
    use ChangesSettings;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'permission_mode' => ['sometimes', 'nullable', 'string', Rule::in([ToolPolicy::MODE_READONLY, ToolPolicy::MODE_MODIFY, ToolPolicy::MODE_FULL])],
            'commands' => ['sometimes', 'nullable', 'array', 'min:1'],
            'commands.*' => ['string', 'distinct', Rule::in(McpScopeSettings::commandNames())],
        ];
    }

    public function messages(): array
    {
        return [
            'commands.*.in' => 'There is no MCP command called :input on this engine.',
            // An empty selection would switch every MCP tool off for every client while the answer still reads
            // `permission_mode: full`; a token's own list refuses it the same way.
            'commands.min' => 'An engine offering no MCP command is not a selection the engine stores: send null to offer the default commands, or name the commands to offer.',
        ];
    }

    /** @return array{permission_mode?: ?string, commands?: ?list<string>} */
    public function changes(): array
    {
        return array_intersect_key($this->validated(), array_flip($this->fields()));
    }

    protected function fields(): array
    {
        return ['permission_mode', 'commands'];
    }
}
