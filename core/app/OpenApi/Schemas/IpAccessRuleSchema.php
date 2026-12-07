<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'IpAccessRule',
    properties: [
        new OA\Property(property: 'id', type: 'string', example: '4f1c9a2b7d3e8c01'),
        new OA\Property(property: 'action', type: 'string', enum: ['allow', 'deny']),
        new OA\Property(property: 'address', type: 'string', example: '203.0.113.0/24', description: 'Canonical address or CIDR range.'),
        new OA\Property(property: 'note', type: 'string', nullable: true, example: 'office'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ],
    type: 'object',
)]
class IpAccessRuleSchema {}
