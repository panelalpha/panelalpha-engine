<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BackupContainer',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 's3-backups'),
        new OA\Property(property: 'driver', type: 'string', enum: ['local', 's3', 'ftp', 'ftps', 'sftp'], example: 's3'),
        new OA\Property(property: 'location', type: 'string', example: 'my-bucket/backups'),
        new OA\Property(property: 'has_credentials', type: 'boolean', example: true),
        new OA\Property(property: 'default', type: 'boolean', example: false, description: 'Whether a caller that names no store backs up into this one'),
        new OA\Property(property: 'read_only', type: 'boolean', example: false, description: 'Whether the store is only read from: nothing is written into it or deleted from it, and every call that would is refused with 409 `backup_container_read_only`'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
    type: 'object',
)]
class BackupContainerSchema {}
