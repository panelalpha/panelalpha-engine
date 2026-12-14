<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Domain',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'user_id', type: 'integer', example: 1, description: 'The project the domain belongs to'),
        new OA\Property(property: 'domain', type: 'string', example: 'johndoe.example.com'),
        new OA\Property(property: 'type', type: 'string', example: 'main', enum: ['main', 'addon', 'subdomain']),
        new OA\Property(property: 'details', type: 'object', properties: [
            new OA\Property(property: 'document_root', type: 'string', example: '/johndoe.example.com/public_html', description: 'Relative to the project\'s home directory'),
            new OA\Property(property: 'redirect_enabled', type: 'boolean', example: false),
            new OA\Property(property: 'redirect_url', type: 'string', nullable: true),
            new OA\Property(property: 'force_https_redirect', type: 'boolean', example: false),
            new OA\Property(property: 'aliases', type: 'array', items: new OA\Items(type: 'string'), example: ['www.johndoe.example.com']),
            new OA\Property(property: 'ssl_disabled', type: 'boolean', example: false, description: 'The domain was added without SSL: it answers plain HTTP only and takes no certificate'),
            new OA\Property(property: 'https_ports', type: 'array', items: new OA\Items(type: 'integer'), example: [443, 8443], description: 'Ports the domain answers HTTPS on; empty when SSL is off'),
            new OA\Property(property: 'https_port', type: 'integer', nullable: true, example: 443, description: 'The one the project\'s public URL names when this is its main domain; null when SSL is off'),
        ]),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
    type: 'object',
)]
class DomainSchema {}
