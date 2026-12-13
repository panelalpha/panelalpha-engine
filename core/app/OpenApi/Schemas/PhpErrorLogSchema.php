<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PhpErrorLog',
    properties: [
        new OA\Property(property: 'lines', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'file', type: 'string', nullable: true, example: 'php_error.log'),
        new OA\Property(property: 'size', type: 'integer', example: 12345),
        new OA\Property(property: 'mtime', type: 'integer', nullable: true, example: 1760176801),
        new OA\Property(property: 'truncated', type: 'boolean', example: true),
        new OA\Property(
            property: 'rotated',
            description: 'The rotations of the log that hold its older lines, newest first; empty for a dind project.',
            type: 'array',
            items: new OA\Items(properties: [
                new OA\Property(property: 'file', type: 'string', example: 'php_error.log.1.gz'),
                new OA\Property(property: 'size', type: 'integer', example: 912345),
                new OA\Property(property: 'mtime', type: 'integer', example: 1760090401),
            ], type: 'object'),
        ),
    ],
    type: 'object',
)]
class PhpErrorLogSchema {}
