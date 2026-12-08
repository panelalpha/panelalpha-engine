<?php

namespace App\Http\Controllers;

use App\Http\Requests\System\MailFailuresRequest;
use App\Lib\Mail\EximFailureLog;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * What became of the mail the server's relay took: the deliveries Exim failed. A token scoped to some projects is
 * refused, as on every global route.
 */
class SystemMailController extends Controller
{
    #[OA\Get(
        path: '/system/mail/failures',
        summary: 'List the mail deliveries the relay failed',
        description: 'Every delivery the server\'s mail relay (Exim) failed or gave up on since `since`, newest first: '
            .'the time (UTC), Exim\'s message id (the `id=` in its `250 OK` reply to whoever handed the message over), '
            .'the envelope sender, the recipient and the error the remote server or Exim gave. `status` is `failed` '
            .'(refused, unroutable) or `given_up` (Exim retried too long). Read from Exim\'s main log, which the engine '
            .'keeps in logs/exim and rotates daily for 30 days, so it answers nothing older; no message content is ever '
            .'returned. A failure\'s bounce to the engine\'s own `*.panelalpha.direct` sending name is dropped, so this is '
            .'where that failure shows. `meta.log` is `readable`, or `missing` until the mail container writes its log '
            .'there (it is recreated by the update that brings this), or `unreadable`. Refused with 403 for a token '
            .'scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Lists the mail the server\'s relay (Exim) failed to deliver or gave up on since a time, newest first: time, Exim message id, sender, recipient and the error, never the message content. meta.log says whether the log could be read. Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'since', description: 'Only failures logged at or after this: '.MailFailuresRequest::SINCE_EXPECTED.'. The last 7 days when omitted.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'limit', description: 'The most failures to return, newest first.', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: EximFailureLog::DEFAULT_LIMIT, minimum: 1, maximum: EximFailureLog::MAX_LIMIT)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The failed deliveries', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/MailFailure')),
                    new OA\Property(property: 'meta', properties: [
                        new OA\Property(property: 'since', type: 'string', format: 'date-time'),
                        new OA\Property(property: 'limit', type: 'integer'),
                        new OA\Property(property: 'log', type: 'string', enum: [EximFailureLog::LOG_READABLE, EximFailureLog::LOG_MISSING, EximFailureLog::LOG_UNREADABLE]),
                    ], type: 'object'),
                ],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function failures(MailFailuresRequest $request, EximFailureLog $log): JsonResponse
    {
        $since = $request->since();
        $limit = $request->limit();
        $read = $log->since($since, $limit);

        return new JsonResponse([
            'data' => $read['failures'],
            'meta' => [
                'since' => gmdate(DATE_ATOM, $since),
                'limit' => $limit,
                'log' => $read['log'],
            ],
        ]);
    }
}
