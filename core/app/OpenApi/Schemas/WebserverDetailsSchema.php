<?php

namespace App\OpenApi\Schemas;

use App\System\Services\Webserver\PhpServer;
use App\System\Services\Webserver\ProxyServer;
use App\System\Services\Webserver\WebserverServers;
use OpenApi\Attributes as OA;

/**
 * A request goes proxy server -> PHP webserver -> PHP: nginx-proxy on 80/443, then what serves PHP sites behind it,
 * then php-fpm or lsphp in the account container. `version` and `slug` describe the proxy server, `name` the stack.
 */
#[OA\Schema(
    schema: 'WebserverDetails',
    description: 'The request flow: proxy server -> PHP webserver -> PHP.',
    properties: [
        new OA\Property(
            property: 'proxy_server',
            type: 'string',
            enum: ProxyServer::CHOICES,
            example: 'nginx-proxy',
            description: 'The webserver on 80/443: TLS and certificates, ModSecurity, site passwords, logs and statistics, '
                .'and the routing of Docker projects and the panel. `nginx-proxy` (the default) does all of it; an edge '
                .'server does it exactly as before Docker projects existed and forwards Docker projects and the panel to '
                .'nginx-proxy on 127.0.0.1:8099. Change it with PUT /system/proxy-server.',
        ),
        new OA\Property(
            property: 'proxy_server_choices',
            type: 'array',
            items: new OA\Items(type: 'string', enum: ProxyServer::CHOICES),
            example: ['nginx-proxy', 'apache', 'nginx', 'litespeed', 'openlitespeed'],
            description: 'The proxy server values PUT /system/proxy-server accepts.',
        ),
        new OA\Property(
            property: 'edge_mode',
            type: 'boolean',
            example: false,
            description: 'True while an edge server holds 80/443: it serves the PHP sites itself, so `php_webserver` is '
                .'the edge server and PUT /system/php-webserver is refused.',
        ),
        new OA\Property(
            property: 'php_webserver',
            type: 'string',
            enum: PhpServer::CHOICES,
            example: 'account',
            description: 'What serves PHP hosting sites: `account` is Apache inside each account container (the '
                .'default); apache, nginx, litespeed and openlitespeed are one shared webserver behind nginx-proxy on '
                .'127.0.0.1:8098, serving every PHP site. In edge mode this is the edge server itself. Change it with '
                .'PUT /system/php-webserver.',
        ),
        new OA\Property(
            property: 'php',
            description: 'What runs PHP in the account container. Each site\'s own version is its domain\'s `php_version`.',
            properties: [
                new OA\Property(property: 'runtime', type: 'string', enum: ['php-fpm', 'lsphp'], example: 'php-fpm', description: 'lsphp behind litespeed and openlitespeed, php-fpm behind every other PHP webserver.'),
                new OA\Property(property: 'versions', type: 'array', items: new OA\Items(type: 'string'), example: ['8.2', '8.3', '8.4'], description: 'The PHP versions an account can choose.'),
            ],
            type: 'object',
        ),
        new OA\Property(
            property: 'servers',
            description: 'Each webserver container of the current mode, running or not, then any other webserver container '
                .'the engine still has: nginx-proxy on 80/443 (`front`) and the shared PHP server on 127.0.0.1:8098 '
                .'(`php_webserver`); or an edge server on 80/443 (`edge`) and nginx-proxy on 127.0.0.1:8099 '
                .'(`internal_proxy`); or a 1.x front not moved yet (`front`). A server the host state names but whose '
                .'container is gone is `missing`; a container no longer part of the mode (a switch in progress, or one a '
                .'failed switch left) has `configured: false`. The states are read at most every few seconds.',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'role', type: 'string', enum: WebserverServers::ROLES, example: 'front'),
                    new OA\Property(property: 'service', type: 'string', enum: ['sites-http', 'sites-proxy', 'sites-backend'], example: 'sites-http', description: 'The engine\'s compose service.'),
                    new OA\Property(property: 'slug', type: 'string', example: 'nginx-proxy', description: 'The webserver the container runs: its label, else what the host state names.'),
                    new OA\Property(property: 'name', type: 'string', example: 'nginx-proxy'),
                    new OA\Property(property: 'version', type: 'string', nullable: true, example: '1.31.9', description: 'The version the running server reports, read in its own container at most every few minutes; null while it is not running or cannot be read.'),
                    new OA\Property(property: 'configured', type: 'boolean', example: true, description: 'Whether the host state says this mode runs it.'),
                    new OA\Property(property: 'state', type: 'string', example: 'running', description: 'Docker\'s state (`running`, `restarting`, `exited`, `paused`, `created`, `dead`), `missing` when there is no container, `unknown` when the containers could not be read.'),
                    new OA\Property(property: 'health', type: 'string', nullable: true, example: null, description: 'Docker\'s health status, null without a health check.'),
                    new OA\Property(property: 'started_at', type: 'string', format: 'date-time', nullable: true, example: '2026-12-06T10:00:00.123456789Z'),
                    new OA\Property(property: 'finished_at', type: 'string', format: 'date-time', nullable: true, example: null, description: 'When a server that is not running stopped.'),
                    new OA\Property(property: 'exit_code', type: 'integer', nullable: true, example: null, description: 'A stopped server\'s exit code.'),
                    new OA\Property(property: 'restart_count', type: 'integer', nullable: true, example: 0),
                    new OA\Property(property: 'image', type: 'string', nullable: true, example: 'ghcr.io/panelalpha/app-nginx:v2.5.0'),
                    new OA\Property(
                        property: 'ports',
                        description: 'The ports the engine configures the server to hold: `http`/`https` on 80/443, '
                            .'`internal_http` (127.0.0.1:8099), `php_sites` (127.0.0.1:8098), the panel\'s `client_area` '
                            .'and `admin_area` (e.g. 8443), `project_https` (a project\'s HTTPS port besides 443) and '
                            .'LiteSpeed\'s `web_admin` (7080).',
                        type: 'array',
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'port', type: 'integer', example: 443),
                                new OA\Property(property: 'address', type: 'string', example: '*', description: '`*` for the host\'s addresses, else the one address.'),
                                new OA\Property(property: 'purpose', type: 'string', enum: ['http', 'https', 'internal_http', 'php_sites', 'client_area', 'admin_area', 'project_https', 'web_admin'], example: 'https'),
                            ],
                            type: 'object',
                        ),
                    ),
                ],
                type: 'object',
            ),
        ),
        new OA\Property(
            property: 'name',
            type: 'string',
            example: 'Nginx + Apache',
            description: 'The stack\'s name: nginx-proxy, then the PHP webserver behind it. `Nginx + Apache` while Apache '
                .'runs in each account container (`account`) or as the shared PHP webserver; `Nginx + Nginx`, '
                .'`Nginx + LiteSpeed` or `Nginx + OpenLiteSpeed` behind the other shared ones.',
        ),
        new OA\Property(
            property: 'version',
            type: 'string',
            example: 'nginx 1.31.9',
            nullable: true,
            description: 'The version the running proxy server reports, read at most every few minutes (`nginx <version>` '
                .'for nginx-proxy). Null when it cannot be read.',
        ),
        new OA\Property(property: 'slug', type: 'string', enum: ['nginx-proxy', 'nginx', 'apache', 'litespeed', 'openlitespeed'], example: 'nginx-proxy', description: 'The proxy server, as `proxy_server`.'),
        new OA\Property(
            property: 'metadata',
            type: 'object',
            description: 'When the PHP webserver is litespeed or openlitespeed: `web_panel_port` and `web_panel_username`, '
                .'and LiteSpeed\'s `serial_number`. Empty otherwise.',
        ),
    ],
    type: 'object',
)]
class WebserverDetailsSchema {}
