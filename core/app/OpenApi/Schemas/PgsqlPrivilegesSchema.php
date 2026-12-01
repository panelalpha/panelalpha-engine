<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PgsqlPrivileges',
    properties: [
        new OA\Property(
            property: 'data',
            type: 'string',
            description: '`ALL PRIVILEGES`, the comma-separated privileges the user holds on the database\'s tables (and TEMPORARY), or an empty string when it holds none.',
            example: 'SELECT, INSERT, UPDATE, DELETE',
        ),
    ],
    type: 'object',
)]
class PgsqlPrivilegesSchema {}
