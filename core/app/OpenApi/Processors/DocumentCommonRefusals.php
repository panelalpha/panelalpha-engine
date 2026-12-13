<?php

namespace App\OpenApi\Processors;

use OpenApi\Analysis;
use OpenApi\Annotations as OA;
use OpenApi\Context;
use OpenApi\Undefined;

/**
 * Adds the answers every operation can give before its own code runs, so a client generated from the document has a
 * branch for them: 401 on each operation that takes the bearer token, and 400 `invalid_json` on each that reads a
 * body. Both come from the `api` middleware, not from the controllers, so no operation declared them. A 401 the
 * operation documents itself is kept as written; a 400 it documents for its own reasons also gets the JSON sentence.
 */
class DocumentCommonRefusals
{
    public function __invoke(Analysis $analysis): void
    {
        foreach ($analysis->getAnnotationsOfType(OA\Operation::class) as $operation) {
            if (self::takesTheToken($operation)) {
                self::add($analysis, $operation, 401, 'The bearer token is missing, unknown, revoked or expired. Nothing was done.', 'ErrorResponse', null);
            }

            if (! Undefined::isDefault($operation->requestBody)) {
                self::add($analysis, $operation, 400, 'The body was sent as JSON that does not parse (`code: invalid_json`). Nothing was done.', 'ValidationErrorResponse', 'invalid_json');
            }
        }
    }

    private static function takesTheToken(OA\Operation $operation): bool
    {
        if (Undefined::isDefault($operation->security)) {
            return false;
        }

        foreach ($operation->security as $requirement) {
            if (is_array($requirement) && array_key_exists('bearerAuth', $requirement)) {
                return true;
            }
        }

        return false;
    }

    private static function add(Analysis $analysis, OA\Operation $operation, int $status, string $description, string $schema, ?string $code): void
    {
        $responses = Undefined::isDefault($operation->responses) ? [] : $operation->responses;

        foreach ($responses as $response) {
            if ((string) $response->response === (string) $status) {
                $documented = Undefined::isDefault($response->description) ? '' : $response->description;

                if ($code !== null && ! str_contains($documented, $code)) {
                    $response->description = ltrim(rtrim($documented, '. ').'. Also: '.$description, '. ');
                }

                return;
            }
        }

        $context = new Context(['generated' => true], $operation->_context);
        $response = new OA\Response([
            'response' => $status,
            'description' => $description,
            'content' => [
                'application/json' => new OA\MediaType([
                    'mediaType' => 'application/json',
                    'schema' => new OA\Schema(['ref' => '#/components/schemas/'.$schema, '_context' => $context]),
                    '_context' => $context,
                ]),
            ],
            '_context' => $context,
        ]);
        $analysis->addAnnotation($response, $context);

        $responses[] = $response;
        $operation->responses = $responses;
    }
}
