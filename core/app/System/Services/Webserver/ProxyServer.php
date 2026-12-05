<?php

namespace App\System\Services\Webserver;

/**
 * What holds 80/443 on the host, read from the host-state link `docker-compose.yml-webserver` that
 * docker-compose.yml includes: nginx-proxy (the default) or one of the four edge servers.
 *
 * A request goes proxy server -> PHP webserver -> PHP. With nginx-proxy as the proxy server, nginx-proxy does all of
 * it: TLS, Docker projects, the panel, ModSecurity, site passwords, and PHP sites through the PHP webserver behind it.
 *
 * An edge server is the customer's own webserver at the edge, exactly as before Docker projects existed: it serves
 * the PHP sites itself (docroot /home/<user>, PHP in the account container), and for every Docker project and for the
 * bare host IP it renders one generic vhost that terminates TLS and forwards everything to nginx-proxy on
 * 127.0.0.1:8099. That internal nginx-proxy keeps routing Docker projects (zero-downtime RouteSwitch, WebSockets, site
 * passwords, suspension pages, logs and statistics) and keeps binding every port it serves alone: the panel's Admin
 * Area on :8443, projects' extra HTTP ports, and raw TCP/UDP through `stream {}`.
 */
final class ProxyServer
{
    public const NGINX_PROXY = 'nginx-proxy';

    /** @var list<string> */
    public const EDGE = ['apache', 'nginx', 'litespeed', 'openlitespeed'];

    /** The proxy server values PUT /system/proxy-server and `webserver.sh --proxy-server` accept. */
    public const CHOICES = [self::NGINX_PROXY, ...self::EDGE];

    /** The host-state link docker-compose.yml includes as the front on 80/443. */
    public const COMPOSE_FILE = 'docker-compose.yml-webserver';

    /** The name every front variant's file starts with: `docker-compose.yml-<server>`. */
    public const COMPOSE_FILE_PREFIX = 'docker-compose.yml';

    public const LABEL = 'com.panelalpha.webserver';

    /** The loopback port the edge forwards Docker domains and the panel to while an edge server is the front. */
    public const INTERNAL_HOST = '127.0.0.1';

    public const INTERNAL_PORT = 8099;

    /** The internal nginx-proxy's compose service; `sites-http` is the front, whichever server is. */
    public const INTERNAL_SERVICE = 'sites-proxy';

    /** The host-state link that includes the internal nginx-proxy, or nothing, into docker-compose.yml. */
    public const COMPOSE_INTERNAL_FILE = 'docker-compose.yml-proxy-internal';

    public const INTERNAL_COMPOSE_NONE = 'docker-compose.yml-proxy-internal-none';

    public const INTERNAL_COMPOSE_NGINX_PROXY = 'docker-compose.yml-proxy-internal-nginx-proxy';

    /** @return list<string> */
    public static function choices(): array
    {
        return self::CHOICES;
    }

    public static function isEdge(string $proxyServer): bool
    {
        return in_array($proxyServer, self::EDGE, true);
    }

    public static function isKnown(string $proxyServer): bool
    {
        return in_array($proxyServer, self::CHOICES, true);
    }

    /** host:port the edge forwards a Docker domain (and the panel) to. */
    public static function internalUpstream(): string
    {
        return self::INTERNAL_HOST.':'.self::INTERNAL_PORT;
    }

    /** The server that serves PHP sites while $proxyServer is the front: the edge itself, else the PHP webserver. */
    public static function phpWebserverFor(string $proxyServer, string $phpServer): string
    {
        return self::isEdge($proxyServer) ? $proxyServer : $phpServer;
    }

    /**
     * The label in the compose file's contents, lowercased; `nginx-proxy` when there is none or it is unknown.
     * The four old front variants (`docker-compose.yml-apache` and its siblings) name an edge server.
     */
    public static function fromComposeContents(?string $contents): string
    {
        if (! is_string($contents) || preg_match('/com\.panelalpha\.webserver\s*=\s*([a-z0-9_\-]+)/i', $contents, $m) !== 1) {
            return self::NGINX_PROXY;
        }
        $slug = strtolower($m[1]);

        return self::isKnown($slug) ? $slug : self::NGINX_PROXY;
    }

    /**
     * The one place every reader resolves the proxy server: the facade, the nginx-proxy driver (which renders
     * internally while an edge server is the front) and webserver.sh alike. The file is a symlink to one of the
     * variants, so it is read here, in core, where the engine dir has its host path, and never through the root
     * broker's file actions, which refuse symlinks. A link whose target cannot be read still names its variant.
     */
    public static function fromEngineDir(string $engineDir): string
    {
        $file = rtrim($engineDir, '/').'/'.self::COMPOSE_FILE;
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if (is_string($contents)) {
            return self::fromComposeContents($contents);
        }

        return self::fromLinkTarget(is_link($file) ? readlink($file) : false);
    }

    /** `docker-compose.yml-<server>`, the variant a link points at, as the proxy server; nginx-proxy otherwise. */
    public static function fromLinkTarget(string|false $target): string
    {
        if (! is_string($target) || preg_match('~(?:^|/)'.preg_quote(self::COMPOSE_FILE_PREFIX, '~').'-([a-z-]+)$~', $target, $m) !== 1) {
            return self::NGINX_PROXY;
        }

        return self::isKnown($m[1]) ? $m[1] : self::NGINX_PROXY;
    }

    /**
     * The host-state link that includes the internal nginx-proxy, resolved to `nginx-proxy` or `none`. It is the one
     * statement of edge mode: nginx-proxy exists twice only while an edge server holds 80/443.
     */
    public static function internalFromEngineDir(string $engineDir): string
    {
        $file = rtrim($engineDir, '/').'/'.self::COMPOSE_INTERNAL_FILE;
        $target = is_link($file) ? readlink($file) : false;
        if (is_string($target) && preg_match('~'.preg_quote(self::INTERNAL_COMPOSE_NGINX_PROXY, '~').'$~', $target) === 1) {
            return self::NGINX_PROXY;
        }

        $contents = is_file($file) ? @file_get_contents($file) : false;
        if (is_string($contents) && preg_match('/^\s*sites-proxy:/m', $contents) === 1) {
            return self::NGINX_PROXY;
        }

        return 'none';
    }
}
