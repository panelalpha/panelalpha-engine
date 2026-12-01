<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'BackupKey',
    description: 'The backup keys this engine holds, named by fingerprint. A key itself is never returned.',
    properties: [
        new OA\Property(property: 'set', type: 'boolean', description: 'Whether a current key is set. With one, every manifest.json this engine writes has its secret values sealed; without one they are plain.'),
        new OA\Property(property: 'fingerprint', type: 'string', nullable: true, example: '3f9a1c0b77d2e4a6', description: 'The current key\'s fingerprint: the first 16 hex characters of the SHA-256 of its 32 bytes.'),
        new OA\Property(property: 'set_at', type: 'string', format: 'date-time', nullable: true, description: 'When the current key was first set here.'),
        new OA\Property(property: 'cipher', type: 'string', example: 'xchacha20-poly1305-ietf', description: 'How a secret value is sealed.'),
        new OA\Property(property: 'earlier', type: 'array', description: 'The keys kept for reading manifests written with them.', items: new OA\Items(
            properties: [
                new OA\Property(property: 'fingerprint', type: 'string', example: '8b1d5e2f90c3a7d4'),
                new OA\Property(property: 'set_at', type: 'string', format: 'date-time', nullable: true),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'unreadable', type: 'boolean', description: 'True when keys are stored that this engine cannot read because its APP_KEY changed: no backup or template is written until the key is set again.'),
    ],
    type: 'object',
)]
class BackupKeySchema {}
