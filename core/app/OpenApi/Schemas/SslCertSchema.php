<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SslCert',
    properties: [
        new OA\Property(property: 'domain', type: 'string', example: 'johndoe.example.com'),
        new OA\Property(property: 'issuer', type: 'string', example: "Let's Encrypt"),
        new OA\Property(property: 'valid_from', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'valid_to', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'subject', type: 'string', nullable: true),
        new OA\Property(
            property: 'uncovered_aliases',
            description: 'Aliases the domain serves (www. included) that the certificate does not name: visitors to them get a hostname mismatch. `covers_domain` and `status` are about the domain itself.',
            type: 'array',
            items: new OA\Items(type: 'string'),
            example: ['www.johndoe.example.com'],
        ),
    ],
    type: 'object',
)]
class SslCertSchema {}
