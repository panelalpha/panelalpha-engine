<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Container',
    required: ['name', 'service', 'status', 'status_text', 'health', 'image', 'created_at', 'exit_code', 'ports'],
    properties: [
        new OA\Property(property: 'name', description: 'The container name, as GET /projects/{username}/containers/metrics names it.', type: 'string', example: 'project-app-1'),
        new OA\Property(property: 'service', description: 'The compose service the container runs.', type: 'string', example: 'app'),
        new OA\Property(property: 'status', description: 'The state Docker reports for the container.', type: 'string', enum: ['created', 'running', 'paused', 'restarting', 'removing', 'exited', 'dead'], example: 'running'),
        new OA\Property(property: 'status_text', description: 'The status as `docker ps` words it.', type: 'string', example: 'Up 5 minutes (healthy)'),
        new OA\Property(property: 'health', description: 'The healthcheck result of a running container; null without a healthcheck or when not running.', type: 'string', enum: ['starting', 'healthy', 'unhealthy'], nullable: true, example: 'healthy'),
        new OA\Property(property: 'image', type: 'string', example: 'nginx:alpine'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true, example: '2026-11-20T10:00:00Z'),
        new OA\Property(property: 'exit_code', description: 'The exit code of an exited or dead container, and the last exit of a restarting one; 0 otherwise.', type: 'integer', example: 0),
        new OA\Property(
            property: 'ports',
            description: 'The ports of a running container, one entry for each binding; empty when it has none.',
            type: 'array',
            items: new OA\Items(
                required: ['target_port', 'published_port', 'protocol', 'host_ip'],
                properties: [
                    new OA\Property(property: 'target_port', description: 'The port inside the container.', type: 'integer', example: 1337),
                    new OA\Property(property: 'published_port', description: 'The port the project publishes it on, which a proxy rule forwards to; 0 when it is not published.', type: 'integer', example: 3000),
                    new OA\Property(property: 'protocol', type: 'string', example: 'tcp'),
                    new OA\Property(property: 'host_ip', description: 'The address it is bound to; null when it is not published.', type: 'string', nullable: true, example: '0.0.0.0'),
                ],
                type: 'object',
            ),
        ),
    ],
    type: 'object',
)]
class ContainerSchema {}
