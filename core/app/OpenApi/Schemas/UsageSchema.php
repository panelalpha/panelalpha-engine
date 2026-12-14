<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'UsageQuota',
    properties: [
        new OA\Property(property: 'usage', type: 'integer', example: 123456),
        new OA\Property(property: 'maximum', type: 'integer', nullable: true, example: 10485760, description: 'The limit, in the same unit as usage. -1 when unlimited, null when no limit is set.'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'Usage',
    properties: [
        new OA\Property(
            property: 'storage',
            ref: '#/components/schemas/UsageQuota',
            description: 'MB the project\'s files take: its home without ~/docker. Read from the measurement taken every 15 minutes (GET /projects/{username} `disk`), so it can lag that much; measured on the spot only before the first one. maximum is disk_space_limit in MB; a container project\'s Docker data counts against it too (docker.maximum).',
        ),
        new OA\Property(
            property: 'logs',
            ref: '#/components/schemas/UsageQuota',
            description: 'Bytes the project\'s container logs take on its disk, rotated files included. Not part of storage.usage; 0 for a project without containers of its own. maximum is null.',
        ),
        new OA\Property(
            property: 'docker',
            ref: '#/components/schemas/UsageQuota',
            description: 'Bytes of the project\'s Docker data: what its own Docker keeps in ~/docker (images, build cache, containers and volumes, its databases\' data included) and what its account container keeps outside its home (its writable layer and writable mounts). Not part of storage.usage. Null before the first measurement or without Docker data. maximum is a container project\'s disk_space_limit in bytes (-1 when unlimited, null when no limit is set), the one limit its files and its Docker data share: a deploy stops once storage and docker together pass it. null for a PHP hosting project.',
        ),
        new OA\Property(
            property: 'mysql_storage',
            ref: '#/components/schemas/UsageQuota',
            description: 'Bytes the project\'s MySQL databases hold (data and indexes, as information_schema reports them), read on each call. They live on the database server, so they are part of neither storage.usage, docker nor the disk quota. 0 without databases, null when the database server could not be asked; maximum is null.',
        ),
        new OA\Property(
            property: 'bandwidth',
            ref: '#/components/schemas/UsageQuota',
            description: 'Transfer for the current calendar month in the host timezone, in bytes. maximum is the project bandwidth_limit in bytes; -1 when unlimited, null when no limit is set. The limit is only reported: a project past it keeps serving.',
        ),
        new OA\Property(property: 'addon_domains', ref: '#/components/schemas/UsageQuota'),
        new OA\Property(property: 'subdomains', ref: '#/components/schemas/UsageQuota'),
        new OA\Property(property: 'ftp_accounts', ref: '#/components/schemas/UsageQuota'),
        new OA\Property(property: 'sftp_accounts', ref: '#/components/schemas/UsageQuota'),
        new OA\Property(property: 'mysql_databases', ref: '#/components/schemas/UsageQuota'),
        new OA\Property(property: 'pgsql_databases', ref: '#/components/schemas/UsageQuota'),
    ],
    type: 'object',
)]
class UsageSchema {}
