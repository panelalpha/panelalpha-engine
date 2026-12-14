<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * Only the loopback: config/core/nginx.conf runs realip over both hops (the :2011 -> :80 loopback proxy and
     * the host webserver arriving from the bridge gateway), so REMOTE_ADDR is already the real client. Trusting
     * a wider range would make Laravel process X-Forwarded-For again and let anything inside RFC1918, such as a
     * tenant's build container, claim any address. The loopback stays listed so the chain still resolves if
     * realip is ever turned off.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies = [
        '127.0.0.1',
        '::1',
    ];

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;
}
