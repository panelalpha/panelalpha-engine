<?php

namespace App\OpenApi\Schemas;

use App\System\Services\Webserver\PhpServer;
use OpenApi\Attributes as OA;

/**
 * A request goes proxy server -> PHP webserver -> PHP: nginx-proxy on 80/443, then what serves PHP sites behind it,
 * then php-fpm or lsphp in the account container. `name`, `version` and `slug` describe the proxy server.
 */
#[OA\Schema(
    schema: 'WebserverDetails',
    description: 'The request flow: proxy server -> PHP webserver -> PHP.',
    properties: [
        new OA\Property(
            property: 'proxy_server',
            type: 'string',
            example: 'nginx-proxy',
            description: 'The webserver on 80/443: TLS and certificates, ModSecurity, site passwords, logs and statistics, '
                .'and the routing of Docker projects and the panel. Always nginx-proxy; it cannot be changed.',
        ),
        new OA\Property(
            property: 'php_webserver',
            type: 'string',
            enum: PhpServer::CHOICES,
            example: 'account',
            description: 'What serves PHP hosting sites behind the proxy server: `account` is Apache inside each '
                .'account container (the default); apache, nginx, litespeed and openlitespeed are one shared webserver '
                .'on 127.0.0.1:8098 serving every PHP site. Change it with PUT /system/php-webserver.',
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
        new OA\Property(property: 'name', type: 'string', example: 'Nginx + Apache', description: 'The proxy server\'s name.'),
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
