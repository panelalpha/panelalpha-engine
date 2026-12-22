<?php

namespace App\System\Services\Webserver;

/**
 * Cookie isolation for a classic project on LiteSpeed and OpenLiteSpeed, done in its lsphp: neither server can rewrite
 * a Set-Cookie, and OpenLiteSpeed cannot clear a request's Cookie. The account's prepend carries the nginx rules'
 * patterns, rendered from the account's CookieScope, and the vhost names it as an admin value.
 */
final class LiteSpeedPhpCookieIsolation
{
    public const FILENAME = '.panelalpha-cookie-isolation.php';

    /** Where the vhost config names it: the home is mounted at the same path in the account's container. */
    public const PHP_HOMES_DIR = '/home';

    /** Whether the account has anything to isolate: a name under a shared zone, or a parent a cookie must not name. */
    public static function isNeeded(CookieScope $scope): bool
    {
        return $scope->gated() || $scope->sharedParents !== [];
    }

    /** The home is root's, so the account cannot replace or remove a file at its top. */
    public static function path(string $homesDir, string $username): string
    {
        return rtrim($homesDir, '/').'/'.$username.'/'.self::FILENAME;
    }

    public static function prepend(CookieScope $scope): string
    {
        return rtrim(self::library())."\n\n"
            .'install('.var_export(self::scopeData($scope), true).");\n\n"
            ."if (chainedPrepend(__FILE__) !== null) {\n"
            ."    require chainedPrepend(__FILE__);\n"
            ."}\n";
    }

    /**
     * The patterns the nginx and Apache rules match, as PCRE the prepend runs.
     *
     * @return array{shared_parents: list<string>, exposed: ?string, neighbour: ?string}
     */
    public static function scopeData(CookieScope $scope): array
    {
        $gated = $scope->gated();

        return [
            'shared_parents' => $scope->sharedParents,
            'exposed' => $gated ? '~^'.CookieIsolation::alternation($scope->exposed).'(?::\d+)?$~i' : null,
            'neighbour' => $gated ? '~'.CookieIsolation::neighbourRequestPattern($scope->own).'~i' : null,
        ];
    }

    public static function libraryPath(): string
    {
        return resource_path('php-hosting/cookie-isolation.php');
    }

    /**
     * @return array{cookie_isolation_php_prepend: ?string}
     */
    public static function templateVars(?string $prependPath): array
    {
        return ['cookie_isolation_php_prepend' => $prependPath];
    }

    /**
     * Whether PHP under $openBasedir may open $path: empty sets no limit, else one entry has to be a prefix of it.
     */
    public static function openBasedirAllows(string $openBasedir, string $path): bool
    {
        if (trim($openBasedir) === '') {
            return true;
        }
        foreach (explode(':', $openBasedir) as $entry) {
            $entry = trim($entry);
            if ($entry !== '' && $entry !== '.' && str_starts_with($path, $entry)) {
                return true;
            }
        }

        return false;
    }

    /** The open_basedir a .htaccess gives as a php_value, the last one as the server applies them; empty when none does. */
    public static function htaccessOpenBasedir(string $htaccess): string
    {
        $value = '/^[ \t]*php_(?:admin_)?value[ \t]+open_basedir[ \t]+(?:"([^"]*)"|\'([^\']*)\'|(\S+))/mi';
        if (preg_match_all($value, $htaccess, $matches, PREG_SET_ORDER) < 1) {
            return '';
        }

        return implode('', array_slice($matches[count($matches) - 1], 1));
    }

    private static function library(): string
    {
        $library = file_get_contents(self::libraryPath());
        if (! is_string($library)) {
            throw new \RuntimeException('Cannot read the PHP cookie isolation library.');
        }

        return $library;
    }
}
