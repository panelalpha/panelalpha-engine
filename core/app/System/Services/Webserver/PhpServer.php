<?php

namespace App\System\Services\Webserver;

use App\Models\User;

/**
 * Which webserver serves PHP hosting sites behind nginx-proxy, read from the host state file
 * `docker-compose.yml-php-server` that docker-compose.yml includes.
 *
 * nginx-proxy is the front on 80/443 for every engine: TLS, DinD projects, the panel, ModSecurity and site passwords
 * stay there. `account` (the default, and what every engine without the file runs) keeps Apache inside each account
 * container. apache, nginx, litespeed and openlitespeed run one shared `sites-backend` container that serves every
 * PHP site the Engine 1.0 way, from /home with PHP in the account container, on 127.0.0.1:8098 behind the front.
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

    /** The PHP webserver values PUT /system/php-webserver and `webserver.sh --php-webserver` accept. */
    public const CHOICES = [self::ACCOUNT, ...self::SHARED];

    /** @return list<string> */
    public static function choices(): array
    {
        return self::CHOICES;
    }

    public static function isShared(string $phpServer): bool
    {
        return in_array($phpServer, self::SHARED, true);
    }

    /**
     * Whether the proxy server routes this account's sites to the PHP webserver: PHP hosting only. Docker (dind) and
     * git projects always go to their own container, so the PHP webserver never renders them.
     */
    public static function servesUser(?User $user): bool
    {
        return $user !== null && $user->getTemplate() !== 'dind' && ! $user->hasGitProject();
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

    /**
     * The one place every reader resolves the PHP server: the facade (PHP stack, reloads, details) and the
     * nginx-proxy vhosts alike. The file is a symlink to one of the variants (webserver.sh, the installer), so it is
     * read here, in core, where the engine dir has its host path, and never through the root broker's file actions,
     * which refuse symlinks. A link whose target cannot be read still names its variant.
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

    /**
     * The shared PHP webservers that run, from `docker.containersLabelled` with {@see LABEL}: a line per container,
     * name, state and label value tab-separated. Sorted and without repeats; a value that names no shared webserver
     * is kept as it is, so it matches none.
     *
     * @return list<string>
     */
    public static function runningFromListing(string $listing): array
    {
        $running = [];
        foreach (preg_split('/\R/', trim($listing)) ?: [] as $line) {
            $fields = explode("\t", $line);
            if (count($fields) === 3 && $fields[1] === 'running') {
                $running[strtolower(trim($fields[2]))] = true;
            }
        }
        $running = array_map('strval', array_keys($running));
        sort($running);

        return $running;
    }

    /** `docker-compose.yml-php-server-<server>`, the variant a link points at, as the server; `account` otherwise. */
    public static function fromLinkTarget(string|false $target): string
    {
        if (! is_string($target) || preg_match('~(?:^|/)'.preg_quote(self::COMPOSE_FILE, '~').'-([a-z]+)$~', $target, $m) !== 1) {
            return self::ACCOUNT;
        }

        return self::isShared($m[1]) ? $m[1] : self::ACCOUNT;
    }
}
