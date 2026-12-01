<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Backup',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'username', type: 'string', example: 'myproject'),
        new OA\Property(property: 'container_id', type: 'integer', example: 1),
        new OA\Property(property: 'kind', type: 'string', enum: ['manual', 'scheduled'], example: 'manual'),
        new OA\Property(property: 'note', type: 'string', nullable: true),
        new OA\Property(property: 'contents', type: 'object', nullable: true,
            properties: [
                new OA\Property(property: 'files', type: 'boolean'),
                new OA\Property(property: 'databases', type: 'boolean'),
            ]),
        new OA\Property(property: 'async_status', type: 'object', nullable: true,
            description: 'Where each operation on the backup stands, and the task that runs it.',
            properties: [
                new OA\Property(property: 'backup', type: 'string', enum: ['pending', 'running', 'completed', 'failed']),
                new OA\Property(property: 'restore', type: 'string', enum: ['pending', 'running', 'completed', 'failed'],
                    description: 'The latest restore; absent until one is asked for.'),
                new OA\Property(property: 'delete', type: 'string', enum: ['pending', 'running', 'failed'],
                    description: 'Absent until a delete is asked for; a deleted backup is gone.'),
                new OA\Property(property: 'source', type: 'string', enum: ['api', 'schedule', 'artisan'], description: 'What asked for the backup.'),
                new OA\Property(property: 'backup_task_id', type: 'integer', description: 'The task that takes the backup.'),
                new OA\Property(property: 'restore_task_id', type: 'integer', description: 'The latest restore\'s task.'),
                new OA\Property(property: 'delete_task_id', type: 'integer', description: 'The delete\'s task.'),
                new OA\Property(property: 'task_id', type: 'integer',
                    description: 'The task of the latest of those operations. `project:backup:create`, `project:backup:restore` and '
                        .'`project:backup:delete` run in-process with no task, and set or move none of these ids.'),
            ]),
        new OA\Property(property: 'error', type: 'string', nullable: true),
        new OA\Property(property: 'size_bytes', type: 'integer', example: 1048576),
        new OA\Property(property: 'encryption', nullable: true, properties: [
            new OA\Property(property: 'cipher', type: 'string', example: 'xchacha20-poly1305-ietf', description: 'Only for a sealed manifest.'),
            new OA\Property(property: 'key_fingerprint', type: 'string', example: '3f9a1c0b77d2e4a6', description: 'Only for a sealed manifest: the backup key its secret values are sealed with.'),
            new OA\Property(property: 'readable', type: 'boolean', description: 'Only for a sealed manifest: whether this engine holds that key now (GET /system/backup-key).'),
            new OA\Property(property: 'recorded', type: 'boolean', enum: [false], description: 'Only in `{"recorded": false}`, the whole value for a backup whose manifest was written before the engine recorded this: it may be plain or sealed, and only the store says which (GET /backup-containers/{container}/stored-backups/{project}/{backup}).'),
        ], type: 'object', description: 'How the secret values of the backup\'s manifest.json are sealed, as the engine recorded it on the backup when it wrote the manifest; no manifest is read for it. One of three: null for plain secret values, and for a backup with no manifest (one still being written, a failed one, one older than manifests); `{cipher, key_fingerprint, readable}` for a manifest sealed with a backup key, `readable` judged by the keys held now; `{"recorded": false}` for a backup written before the engine recorded it, which is unknown and must not be read as plain.'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'container', ref: '#/components/schemas/BackupContainer', nullable: true),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(
            properties: [
                new OA\Property(property: 'id', type: 'integer'),
                new OA\Property(property: 'remote_path', type: 'string', example: 'myproject/1/files.tar.gz'),
                new OA\Property(property: 'size_bytes', type: 'integer'),
                new OA\Property(property: 'details', type: 'object', properties: [
                    new OA\Property(
                        property: 'type',
                        type: 'string',
                        enum: ['files', 'config', 'volume', 'database', 'manifest'],
                        description: '`config` is a container project\'s ~/.panelalpha; `manifest` is manifest.json, the project\'s settings and every other item with its checksum.',
                    ),
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'sha256', type: 'string'),
                    new OA\Property(property: 'scope', type: 'string', nullable: true),
                    new OA\Property(property: 'docker_name', type: 'string', nullable: true),
                ]),
            ],
            type: 'object',
        )),
    ],
    type: 'object',
)]
class BackupSchema {}
