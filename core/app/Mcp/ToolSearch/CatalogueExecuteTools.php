<?php

namespace App\Mcp\ToolSearch;

use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\ExecuteTools;

/**
 * laravel/mcp's execute_tools with refusals that name the member at fault and the shape it takes. The package's rules
 * called an arguments string "must be an array" (it takes an object), and a call with a key it does not know "must be
 * an array", which names neither the key nor what is wrong with it.
 */
class CatalogueExecuteTools extends ExecuteTools
{
    private const CALL_KEYS = ['name', 'arguments'];

    /**
     * @return array<int, Response>
     */
    public function handle(Request $request): array
    {
        $calls = $request->get('calls');
        $errors = $this->callsErrors($calls);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var list<array{name: string, arguments?: array<string, mixed>}> $calls */
        return $this->catalog->execute($calls, $request);
    }

    /**
     * @return array<string, string>
     */
    private function callsErrors(mixed $calls): array
    {
        $shape = "The calls field must be a list of 1 to {$this->maxToolCalls} calls, each {\"name\": ..., \"arguments\": {...}}.";
        if ($calls === null) {
            return ['calls' => 'The calls field is required. '.$shape];
        }
        if (! is_array($calls) || ! array_is_list($calls) || $calls === [] || count($calls) > $this->maxToolCalls) {
            return ['calls' => $shape];
        }

        $errors = [];
        foreach ($calls as $index => $call) {
            $errors += $this->callErrors("calls.{$index}", $call);
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function callErrors(string $at, mixed $call): array
    {
        if (! is_array($call) || ($call !== [] && array_is_list($call))) {
            return [$at => "The {$at} field must be an object with name and arguments."];
        }

        $errors = [];
        foreach (array_keys($call) as $key) {
            if (! in_array($key, self::CALL_KEYS, true)) {
                $errors["{$at}.{$key}"] = "The {$at}.{$key} field is not allowed; a call takes only name and arguments.";
            }
        }

        $name = $call['name'] ?? null;
        if ($name === null || $name === '') {
            $errors["{$at}.name"] = "The {$at}.name field is required.";
        } elseif (! is_string($name) || strlen($name) > 255) {
            $errors["{$at}.name"] = "The {$at}.name field must be a tool name: a string of at most 255 characters.";
        }

        if (array_key_exists('arguments', $call)) {
            $arguments = $call['arguments'];
            if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
                $errors["{$at}.arguments"] = "The {$at}.arguments field must be an object.";
            }
        }

        return $errors;
    }
}
