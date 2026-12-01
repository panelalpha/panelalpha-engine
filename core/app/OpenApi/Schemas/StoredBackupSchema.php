<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'StoredBackup',
    description: 'A project\'s backup in a backup store, read from the store: its checked manifest and what the folder holds.',
    properties: [
        new OA\Property(property: 'project', type: 'string', example: 'shop', description: 'The name the project had on the engine that wrote the backup.'),
        new OA\Property(property: 'backup', type: 'integer', example: 12, description: 'The backup\'s id on that engine.'),
        new OA\Property(property: 'container_id', type: 'integer', example: 1, description: 'The backup container it was read through.'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'kind', type: 'string', example: 'manual'),
        new OA\Property(property: 'contents', properties: [
            new OA\Property(property: 'files', type: 'boolean'),
            new OA\Property(property: 'databases', type: 'boolean'),
        ], type: 'object'),
        new OA\Property(property: 'size_bytes', type: 'integer', description: 'What the backup\'s folder holds, the manifest included.'),
        new OA\Property(property: 'runtime', type: 'string', enum: ['container', 'php_hosting']),
        new OA\Property(property: 'encryption', nullable: true, properties: [
            new OA\Property(property: 'cipher', type: 'string', example: 'xchacha20-poly1305-ietf'),
            new OA\Property(property: 'key_fingerprint', type: 'string', example: '3f9a1c0b77d2e4a6', description: 'The backup key its secret values are sealed with.'),
            new OA\Property(property: 'readable', type: 'boolean', description: 'Whether this engine holds that key (GET /system/backup-key), so can restore it.'),
        ], type: 'object', description: 'How the manifest\'s secret values are sealed; null when they are plain.'),
        new OA\Property(property: 'manifest', type: 'object', description: 'manifest.json: `schema_version`, `backup`, `project`, '
            .'`limits`, `domains` (with kept certificates), `php`, `cron_jobs`, `environment`, `deploy`, `mysql`, `ftp_accounts`, '
            .'`sftp_accounts`, `access`, `wordpress`, `items` with their sha256, and `incomplete`. Its secret values are never '
            .'returned: a plain manifest (schema_version 1) is shown with `{"hidden": true}` in place of each, one sealed with a backup key '
            .'(schema_version 2, `encryption`) with `{"encrypted": true}`. A secret value that is null stays null in a plain manifest.'),
        new OA\Property(property: 'items_present', type: 'array', items: new OA\Items(type: 'string'), description: 'The items in the folder at the size the manifest lists.'),
        new OA\Property(property: 'missing', type: 'array', items: new OA\Items(type: 'string'), description: 'The items the manifest lists that are not there, or not at that size.'),
        new OA\Property(property: 'restorable', type: 'boolean', description: 'Whether POST /projects or PUT /projects/{username}/source would take it as a `backup` source.'),
        new OA\Property(property: 'refusal', nullable: true, properties: [
            new OA\Property(property: 'code', type: 'string', enum: ['backup_key_mismatch', 'backup_not_whole', 'manifest_incomplete', 'backup_items_missing', 'restore_into_pgsql_unsupported']),
            new OA\Property(property: 'message', type: 'string'),
        ], type: 'object', description: 'Why it is not restorable; null when it is.'),
    ],
    type: 'object',
)]
class StoredBackupSchema {}
