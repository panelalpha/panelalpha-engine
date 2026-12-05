<?php

namespace App\System\Services\Webserver;

/**
 * Which webserver serves PHP hosting sites behind nginx-proxy, read from the host state file
 * `docker-compose.yml-php-server` that docker-compose.yml includes.
 *
 * nginx-proxy is the front on 80/443 for every engine: TLS, DinD projects, the panel, ModSecurity and site passwords
 * stay there. `account` (the default, and what every engine without the file runs) keeps Apache inside each account
 * container. apache, nginx, litespeed and openlitespeed run one shared `sites-backend` container that serves every
 * PHP site the 1.x way, from /home with PHP in the account container, on 127.0.0.1:8098 behind the front.
 */
final class PhpServer
{
    public const ACCOUNT = 'account';

    /** @var list<string> */
    public const SHARED = ['apache', 'nginx', 'litespeed', 'openlitespeed'];

    public const COMPOSE_FILE = 'docker-compose.yml-php-server';

    public const LABEL = 'com.panelalpha.php-server';

    public const SERVICE = 'sites-backend';

    public const LISTEN_HOST = '127.0.0.1';

    public const LISTEN_PORT = 8098;

    /** The values `change-webserver` and `webserver.sh --set` accept for the PHP server. */
    public static function choices(): array
    {
        return [self::ACCOUNT, ...self::SHARED];
    }

    public static function isShared(string $phpServer): bool
    {
        return in_array($phpServer, self::SHARED, true);
    }

    /** host:port the front proxies a PHP site to while a shared PHP server runs. */
    public static function upstream(): string
    {
        return self::LISTEN_HOST.':'.self::LISTEN_PORT;
    }

    /** The label in the compose file's contents, lowercased; `account` when there is none or it is unknown. */
    public static function fromComposeContents(?string $contents): string
    {
        if (! is_string($contents) || preg_match('/com\.panelalpha\.php-server\s*=\s*([a-z0-9_\-]+)/i', $contents, $m) !== 1) {
            return self::ACCOUNT;
        }
        $slug = strtolower($m[1]);

        return self::isShared($slug) ? $slug : self::ACCOUNT;
    }

    public static function fromEngineDir(string $engineDir): string
    {
        $file = rtrim($engineDir, '/').'/'.self::COMPOSE_FILE;
        if (! is_file($file)) {
            return self::ACCOUNT;
        }

        return self::fromComposeContents(@file_get_contents($file) ?: null);
    }
}
