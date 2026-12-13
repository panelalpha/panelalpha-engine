<?php

namespace App\Http\Middleware;

use App\Mcp\McpSessions;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 400 for a body that is not JSON and 404 for a session id this engine
 * never issued; the id the server hands back on initialize is what it remembers.
 * An `initialize` is served whatever session id it carries: it starts a new
 * session, so a client holding a stale id is never stuck at 404.
 * A batch and an `id` that is not a string or an integer are refused here
 * with what to send instead: laravel/mcp answers both with
 * a sentence that does not say what is wrong.
 */
class McpTransportMiddleware
{
    public const SESSION_HEADER = 'Mcp-Session-Id';

    public const PARSE_ERROR = -32700;

    public const SESSION_NOT_FOUND = -32000;

    public const INVALID_REQUEST = -32600;

    public const NO_BATCHES = 'Invalid Request: batches are not supported; send one JSON-RPC message per request.';

    public const BAD_ID = 'Invalid Request: the [id] member must be a string or an integer.';

    public const BIG_ID = 'Invalid Request: the [id] member is an integer outside '.PHP_INT_MIN.' to '.PHP_INT_MAX.'; send a smaller one, or a string.';

    public const UNKNOWN_SESSION = 'Session not found. Send initialize without the Mcp-Session-Id header to start a new session.';

    public function __construct(private readonly McpSessions $sessions) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $message = json_decode((string) $request->getContent(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->refuse(Response::HTTP_BAD_REQUEST, self::PARSE_ERROR, 'Parse error: Invalid JSON was received by the server.', null);
        }

        if (is_array($message) && $message !== [] && array_is_list($message)) {
            return $this->refuse(Response::HTTP_BAD_REQUEST, self::INVALID_REQUEST, self::NO_BATCHES, null);
        }

        if (is_array($message) && array_key_exists('id', $message) && ! is_int($message['id']) && ! is_string($message['id'])) {
            return $this->refuse(Response::HTTP_BAD_REQUEST, self::INVALID_REQUEST, $this->isBigInteger($request) ? self::BIG_ID : self::BAD_ID, null);
        }

        $session = (string) $request->header(self::SESSION_HEADER);
        if ($session !== '' && ! $this->isInitialize($message) && ! $this->sessions->knows($session)) {
            return $this->refuse(Response::HTTP_NOT_FOUND, self::SESSION_NOT_FOUND, self::UNKNOWN_SESSION, $this->requestId($message));
        }

        $response = $next($request);

        $issued = $response->headers->get(self::SESSION_HEADER);
        if (is_string($issued) && $issued !== '') {
            $this->sessions->remember($issued);
        }

        return $response;
    }

    private function refuse(int $status, int $code, string $message, int|string|null $id): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], $status);
    }

    private function isInitialize(mixed $message): bool
    {
        return is_array($message) && ($message['method'] ?? null) === 'initialize';
    }

    /** An integer id too big for PHP decodes as a float, which is not what the client sent: it is told the range. */
    private function isBigInteger(Request $request): bool
    {
        $message = json_decode((string) $request->getContent(), true, 512, JSON_BIGINT_AS_STRING);

        return is_array($message) && is_string($message['id'] ?? null) && preg_match('/^-?\d+$/', $message['id']) === 1;
    }

    private function requestId(mixed $message): int|string|null
    {
        $id = is_array($message) ? ($message['id'] ?? null) : null;

        return is_int($id) || is_string($id) ? $id : null;
    }
}
