<?php

namespace App\OpenApi\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'Container',
    required: ['name', 'service', 'status', 'status_text', 'health', 'image', 'created_at', 'exit_code'],
    properties: [
        new OA\Property(property: 'name', description: 'The container name, as GET /projects/{username}/containers/metrics names it.', type: 'string', example: 'project-app-1'),
        new OA\Property(property: 'service', description: 'The compose service the container runs.', type: 'string', example: 'app'),
        new OA\Property(property: 'status', description: 'The state Docker reports for the container.', type: 'string', enum: ['created', 'running', 'paused', 'restarting', 'removing', 'exited', 'dead'], example: 'running'),
        new OA\Property(property: 'status_text', description: 'The status as `docker ps` words it.', type: 'string', example: 'Up 5 minutes (healthy)'),
        new OA\Property(property: 'health', description: 'The healthcheck result of a running container; null without a healthcheck or when not running.', type: 'string', enum: ['starting', 'healthy', 'unhealthy'], nullable: true, example: 'healthy'),
        new OA\Property(property: 'image', type: 'string', example: 'nginx:alpine'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true, example: '2026-11-20T10:00:00Z'),
        new OA\Property(property: 'exit_code', description: 'The exit code of an exited or dead container; 0 otherwise.', type: 'integer', example: 0),
    ],
    type: 'object',
)]
class ContainerSchema {}
