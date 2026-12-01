<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'StoredBackupSummary',
    description: 'A project\'s backup in a backup store, as its manifest describes it.',
    properties: [
        new OA\Property(property: 'project', type: 'string', example: 'shop', description: 'The name the project had on the engine that wrote the backup.'),
        new OA\Property(property: 'backup', type: 'integer', example: 12, description: 'The backup\'s id on that engine.'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'kind', type: 'string', nullable: true, example: 'manual', description: 'manual, scheduled, or another kind the engine that wrote it gave.'),
        new OA\Property(property: 'contents', nullable: true, properties: [
            new OA\Property(property: 'files', type: 'boolean'),
            new OA\Property(property: 'databases', type: 'boolean'),
        ], type: 'object', description: 'What it holds. A project is made only from one that holds both.'),
        new OA\Property(property: 'size_bytes', type: 'integer', description: 'What the backup\'s folder holds, the manifest included.'),
        new OA\Property(property: 'runtime', type: 'string', nullable: true, enum: ['container', 'php_hosting']),
        new OA\Property(property: 'encryption', nullable: true, properties: [
            new OA\Property(property: 'cipher', type: 'string', example: 'xchacha20-poly1305-ietf'),
            new OA\Property(property: 'key_fingerprint', type: 'string', example: '3f9a1c0b77d2e4a6', description: 'The backup key its secret values are sealed with.'),
            new OA\Property(property: 'readable', type: 'boolean', description: 'Whether this engine holds that key (GET /system/backup-key), so can restore it.'),
        ], type: 'object', description: 'How the manifest\'s secret values are sealed; null when they are plain.'),
        new OA\Property(property: 'error', type: 'string', description: 'Only for a backup whose manifest this engine does not take: `manifest_invalid` or `manifest_schema_unsupported`; the other fields but `project`, `backup` and `size_bytes` are then null.'),
    ],
    type: 'object',
)]
class StoredBackupSummarySchema {}
