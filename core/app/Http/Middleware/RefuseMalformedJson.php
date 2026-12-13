<?php

namespace App\Http\Middleware;

use App\Http\Responses\Refusal;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Answers 400 for a JSON body that does not parse, and 415 for a body sent as a type the API does not read (text/plain,
 * no Content-Type). Laravel reads either as a body that sent nothing, so a create would go on with every field
 * generated.
 */
class RefuseMalformedJson
{
    private const CODE = 'invalid_json';

    public const UNSUPPORTED = 'unsupported_media_type';

    /** The body types Laravel reads into the request's input besides JSON. */
    private const READ = ['application/x-www-form-urlencoded', 'multipart/form-data'];

    public function handle(Request $request, Closure $next): mixed
    {
        $this->readJsonInAnyCase($request);
        if (! $request->isJson()) {
            return $this->unread($request) ?? $next($request);
        }

        $body = trim((string) $request->getContent());
        if ($body === '' || json_validate($body)) {
            return $next($request);
        }

        return Refusal::json(400, 'body', self::CODE, 'The request body is not valid JSON: '.json_last_error_msg().'.', null);
    }

    /**
     * A media type is case-insensitive, but Laravel reads a body as JSON only when its type says `json` in lower case,
     * so `Application/JSON` is read as JSON here.
     */
    private function readJsonInAnyCase(Request $request): void
    {
        $type = (string) $request->headers->get('Content-Type');
        $lower = strtolower($type);
        if ($lower !== $type && (str_contains($lower, '/json') || str_contains($lower, '+json'))) {
            $request->headers->set('Content-Type', $lower);
        }
    }

    private function unread(Request $request): ?JsonResponse
    {
        if (! in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return null;
        }

        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));
        if (in_array($type, self::READ, true) || trim((string) $request->getContent()) === '') {
            return null;
        }

        $sent = $type === '' ? 'with no Content-Type' : "as {$type}";

        return Refusal::json(415, 'body', self::UNSUPPORTED, "The request body was sent {$sent}, which this API does not read; send it as application/json.", null);
    }
}
