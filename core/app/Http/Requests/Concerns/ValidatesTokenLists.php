<?php

namespace App\Http\Requests\Concerns;

use App\Mcp\McpScopeSettings;
use App\Models\User;
use Illuminate\Validation\Validator;

/**
 * A token's `projects` and MCP `commands` lists, checked in one pass after the list itself passed (an array of at most
 * MAX_PROJECTS or MAX_COMMANDS). Per-element rules (`commands.*` with `distinct` and an `in:` list of every command,
 * `projects.*` with one `exists` query each) ran for every element before the size was checked, so 10 000 commands held
 * a PHP worker for a minute and ended in a 500, and 10 000 projects ran 10 000 queries for a 1.7 MB error bag.
 */
trait ValidatesTokenLists
{
    public const MAX_PROJECTS = 500;

    public const MAX_COMMANDS = 1000;

    /** @return list<string> */
    protected static function commandsListRules(string $presence): array
    {
        return [$presence, 'nullable', 'array', 'min:1', 'max:'.self::MAX_COMMANDS];
    }

    /** Every element a string naming a command this engine has, none twice. */
    protected function checkCommands(Validator $validator): void
    {
        $commands = $this->input('commands');
        if ($validator->errors()->has('commands') || ! is_array($commands)) {
            return;
        }

        $known = array_flip(McpScopeSettings::commandNames());
        $seen = [];
        foreach ($commands as $index => $command) {
            $key = "commands.{$index}";
            if (! is_string($command)) {
                $validator->errors()->add($key, "The {$key} field must be a string.");
            } elseif (! isset($known[$command])) {
                $validator->errors()->add($key, "There is no MCP command called {$command} on this engine.");
            } elseif (isset($seen[$command])) {
                $validator->errors()->add($key, "The {$key} field has a duplicate value.");
            } else {
                $seen[$command] = true;
            }
        }
    }

    /** Every element a string naming an existing project, in any letter case as the `exists` rule matched it. */
    protected function checkProjects(Validator $validator): void
    {
        $projects = $this->input('projects');
        if ($validator->errors()->has('projects') || ! is_array($projects)) {
            return;
        }

        $names = array_values(array_unique(array_filter($projects, is_string(...))));
        $known = $names === [] ? [] : User::query()->whereIn('username', $names)->pluck('username')
            ->mapWithKeys(fn (string $username): array => [strtolower($username) => true])
            ->all();
        foreach ($projects as $index => $project) {
            $key = "projects.{$index}";
            if (! is_string($project)) {
                $validator->errors()->add($key, "The {$key} field must be a string.");
            } elseif (! isset($known[strtolower($project)])) {
                $validator->errors()->add($key, "The selected {$key} is invalid.");
            }
        }
    }
}
