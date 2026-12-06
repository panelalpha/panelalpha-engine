<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'MailFailure',
    description: 'One delivery Exim failed, as its main log records it. Never any message content.',
    properties: [
        new OA\Property(property: 'time', type: 'string', format: 'date-time', example: '2026-12-06T21:04:11+00:00'),
        new OA\Property(property: 'id', type: 'string', description: 'Exim\'s message id, as its 250 OK reply gave it (`id=`).', example: '1wSa1b-000ABC-7Q'),
        new OA\Property(property: 'sender', type: 'string', nullable: true, description: 'The envelope sender; "" for a bounce, null when the arrival is older than the log read.', example: 'no-reply@203-0-113-5.panelalpha.direct'),
        new OA\Property(property: 'recipient', type: 'string', example: 'nobody@example.com'),
        new OA\Property(property: 'error', type: 'string', example: 'SMTP error from remote mail server after RCPT TO:<nobody@example.com>: 550 5.1.1 User unknown'),
        new OA\Property(property: 'status', type: 'string', enum: ['failed', 'given_up']),
    ],
    type: 'object',
)]
class MailFailureSchema {}
