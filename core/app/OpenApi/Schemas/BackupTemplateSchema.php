<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BackupTemplate',
    description: 'A template in a backup store, read from the store: its checked manifest and what the folder holds.',
    properties: [
        new OA\Property(property: 'name', type: 'string', example: 'wp-shop'),
        new OA\Property(property: 'container_id', type: 'integer', example: 1, description: 'The backup container it was read through.'),
        new OA\Property(property: 'size_bytes', type: 'integer', description: 'What the template\'s folder holds, the manifest included.'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true, description: 'When it was written, as its manifest says.'),
        new OA\Property(property: 'encryption', nullable: true, properties: [
            new OA\Property(property: 'cipher', type: 'string', example: 'xchacha20-poly1305-ietf'),
            new OA\Property(property: 'key_fingerprint', type: 'string', example: '3f9a1c0b77d2e4a6', description: 'The backup key its secret values are sealed with.'),
            new OA\Property(property: 'readable', type: 'boolean', description: 'Whether this engine holds that key (GET /system/backup-key), so can restore it.'),
        ], type: 'object', description: 'How the manifest\'s secret values are sealed; null when they are plain.'),
        new OA\Property(property: 'manifest', type: 'object', description: 'manifest.json: `schema_version`, `backup` (kind `template`), '
            .'`project` (its `runtime`), `mysql`, `deploy`, `environment`, `wordpress` (with `version` and '
            .'`woocommerce.version`, null when absent), `items` with their sha256, and the other sections of a backup '
            .'manifest. Its secret values are never returned: `{"hidden": true}` stands for each in a plain manifest, `{"encrypted": true}` in one sealed with a backup key.'),
        new OA\Property(property: 'items_present', type: 'array', items: new OA\Items(type: 'string'), description: 'The items in the folder at the size the manifest lists.'),
        new OA\Property(property: 'missing', type: 'array', items: new OA\Items(type: 'string'), description: 'The items the manifest lists that are not there, or not at that size. A template with any is not restored.'),
    ],
    type: 'object',
)]
class BackupTemplateSchema {}
