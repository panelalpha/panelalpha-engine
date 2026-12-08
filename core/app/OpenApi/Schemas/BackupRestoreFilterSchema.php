<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BackupRestoreFilter',
    description: 'Parts of a backup, as its `items` name them in `details`.',
    properties: [
        new OA\Property(property: 'files', type: 'boolean', description: 'The project files; on a container project `~/project` and the account\'s `~/.panelalpha` together.'),
        new OA\Property(property: 'databases', type: 'array', items: new OA\Items(type: 'string'), example: ['shop'],
            description: 'MySQL database names, each the `details.name` of a database item.'),
        new OA\Property(property: 'pgsql_databases', type: 'array', items: new OA\Items(type: 'string'), example: ['shop'],
            description: 'PostgreSQL database names, each the `details.name` of a pgsql_database item.'),
        new OA\Property(property: 'volumes', type: 'array', items: new OA\Items(type: 'string'), example: ['app_data'],
            description: 'Volume names, each the `details.name` of a volume item. A container project only; on PHP hosting 422 `volumes_not_applicable`.'),
    ],
    type: 'object',
)]
class BackupRestoreFilterSchema {}
