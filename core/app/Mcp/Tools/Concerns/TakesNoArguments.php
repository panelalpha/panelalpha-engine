<?php

namespace App\Mcp\Tools\Concerns;

use App\Lib\Findings\Hints\FindingPresenter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * A hand-written tool that takes no arguments refuses one, as every API tool refuses an argument it does not take:
 * project_list_summary {"name": "x"} answered every project as if it had filtered them.
 */
trait TakesNoArguments
{
    /** The refusal, in the {status, data} envelope an API tool answers a bad argument with; null when none was sent. */
    private function argumentsRefusal(Request $request): ?Response
    {
        $names = array_map('strval', array_keys($request->all()));
        if ($names === []) {
            return null;
        }

        $problems = array_map(static fn (string $name): array => [
            'field' => $name,
            'code' => 'unknown_field',
            'message' => "`{$name}` is not an argument of this tool.",
        ], $names);
        $errors = [];
        foreach ($problems as $problem) {
            $errors[$problem['field']][] = $problem['message'];
        }

        return Response::error(json_encode([
            'status' => 422,
            'data' => [
                'message' => $problems[0]['message'],
                'errors' => $errors,
                'problems' => FindingPresenter::problems($problems, null),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
    }
}
