<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BackupTemplateSummary',
    description: 'A folder under a backup store\'s templates/, as the store lists it.',
    properties: [
        new OA\Property(property: 'name', type: 'string', example: 'wp-shop'),
        new OA\Property(property: 'complete', type: 'boolean', description: 'Whether the folder holds manifest.json; false for one a failed write left.'),
        new OA\Property(property: 'size_bytes', type: 'integer'),
    ],
    type: 'object',
)]
class BackupTemplateSummarySchema {}
