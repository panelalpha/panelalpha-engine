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
        new OA\Property(property: 'encryption', nullable: true, properties: [
            new OA\Property(property: 'cipher', type: 'string', example: 'xchacha20-poly1305-ietf'),
            new OA\Property(property: 'key_fingerprint', type: 'string', example: '3f9a1c0b77d2e4a6', description: 'The backup key its secret values are sealed with.'),
            new OA\Property(property: 'readable', type: 'boolean', description: 'Whether this engine holds that key (GET /system/backup-key), so can restore it.'),
        ], type: 'object', description: 'How the manifest\'s secret values are sealed; null when they are plain, and for a folder without a manifest or with one this engine does not take.'),
        new OA\Property(property: 'error', type: 'string', description: 'Only for a template whose manifest this engine does not take: `manifest_invalid` or `manifest_schema_unsupported`.'),
    ],
    type: 'object',
)]
class BackupTemplateSummarySchema {}
