<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'KeptBackup',
    description: 'A backup kept when its project was deleted (`keep_backups`): the usual backup, with what its project was.',
    allOf: [
        new OA\Schema(ref: '#/components/schemas/Backup'),
        new OA\Schema(properties: [
            new OA\Property(property: 'project_username', type: 'string', example: 'shop',
                description: 'The deleted project\'s name. A project created since under that name does not own the backup.'),
            new OA\Property(property: 'project_deleted_at', type: 'string', format: 'date-time'),
            new OA\Property(property: 'project_kind', type: 'string', enum: ['container', 'php_hosting'], nullable: true,
                description: 'The runtime the deleted project had.'),
            new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true,
                description: 'When the daily prune deletes it, by the retention in force now (`deleted_project_backup_days`); '
                    .'null while kept backups stay until they are deleted.'),
        ], type: 'object'),
    ],
)]
class KeptBackupSchema {}
