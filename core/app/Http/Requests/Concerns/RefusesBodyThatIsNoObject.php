<?php

namespace App\Http\Requests\Concerns;

use App\Exceptions\ProblemException;
use App\Mcp\Tools\Api\ApiTool;

/**
 * A JSON body that parses but is a scalar or a list has no fields: its items were reported as unknown fields `0`,
 * `1`, ... and `errors` came out as a list of lists. It is refused as a body that is no JSON object.
 */
trait RefusesBodyThatIsNoObject
{
    /**
     * An empty `[]` is what many clients send for an empty object, so it passes as one; a tool call builds its body
     * from named arguments, so it is always an object.
     *
     * @throws ProblemException 400 invalid_json
     */
    protected function refuseBodyThatIsNoObject(): void
    {
        if (! $this->isJson() || $this->attributes->get(ApiTool::VIA_ATTRIBUTE) === true) {
            return;
        }
        $content = trim((string) $this->getContent());
        if ($content === '') {
            return;
        }

        $body = json_decode($content);
        if ($body === null || $body instanceof \stdClass || $body === []) {
            return;
        }

        $sent = match (true) {
            is_array($body) => 'a list',
            is_string($body) => 'a string',
            is_bool($body) => $body ? 'true' : 'false',
            default => 'a number',
        };
        $e = ProblemException::one('body', 'invalid_json', "The request body must be a JSON object of fields, not {$sent}.");
        $e->status = 400;

        throw $e;
    }
}
