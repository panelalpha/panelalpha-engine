<?php

namespace App\Lib\Project;

use App\Models\User;
use App\System\Services\Webserver\PhpServer;

/**
 * Apache runs PHP through PHP-FPM here, so mod_php's `.htaccess` directives (php_value, php_flag, php_admin_value,
 * php_admin_flag) are commands no loaded module knows: Apache answers 500 for every request the file applies to. Sites
 * moved from mod_php hosts often carry them, so the write warns. Lines inside `<IfModule mod_php...>` are skipped, as
 * Apache skips them too.
 */
final class HtaccessPhpDirectives
{
    /** Lower-cased directive => how it is written, for the message. */
    private const DIRECTIVES = [
        'php_value' => 'php_value',
        'php_flag' => 'php_flag',
        'php_admin_value' => 'php_admin_value',
        'php_admin_flag' => 'php_admin_flag',
    ];

    /**
     * phpServingWebserver() names for an Apache that reads `.htaccess`: the account container's (behind nginx-proxy)
     * and the shared or edge one.
     */
    private const APACHE = ['nginx-proxy', 'apache'];

    /**
     * The mod_php directives Apache would run in $contents, each once, in the order they first appear. `$ifModules`
     * holds one entry per open <IfModule>: whether it is one Apache skips here (a positive test for mod_php).
     *
     * @return list<string>
     */
    public static function directivesIn(string $contents): array
    {
        $found = [];
        $ifModules = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (preg_match('/^\s*<IfModule\s+(!?)\s*"?([^\s">]+)/i', $line, $m) === 1) {
                $ifModules[] = $m[1] === '' && self::namesModPhp($m[2]);

                continue;
            }
            if (preg_match('/^\s*<\/IfModule\s*>/i', $line) === 1) {
                array_pop($ifModules);

                continue;
            }
            if (in_array(true, $ifModules, true) || preg_match('/^\s*([A-Za-z_]+)(?:\s|$)/', $line, $m) !== 1) {
                continue;
            }
            $name = self::DIRECTIVES[strtolower($m[1])] ?? null;
            if ($name !== null && ! in_array($name, $found, true)) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /**
     * What a write of $contents to the `.htaccess` at $path should warn about: nothing unless an Apache serves the
     * project's PHP sites ($phpWebserver, as Webserver::phpServingWebserver() names it).
     *
     * @return list<string>
     */
    public static function warnings(User $user, string $path, string $contents, string $phpWebserver): array
    {
        if (basename($path) !== '.htaccess' || ! in_array($phpWebserver, self::APACHE, true) || ! PhpServer::servesUser($user)) {
            return [];
        }
        $directives = self::directivesIn($contents);
        if ($directives === []) {
            return [];
        }

        return [
            'Apache, the webserver of this project\'s PHP sites, runs PHP through PHP-FPM and does not know '
            .implode(', ', $directives).': while this .htaccess holds them, every page it applies to answers HTTP 500. '
            .'Remove those lines and set the values as the domain\'s PHP directives instead.',
        ];
    }

    /** mod_php's names in an <IfModule> test: mod_php.c, mod_php7.c, php_module, php8_module and the like. */
    private static function namesModPhp(string $module): bool
    {
        return preg_match('/\A(?:mod_php\d*\.c|php\d*_module)\z/i', $module) === 1;
    }
}
