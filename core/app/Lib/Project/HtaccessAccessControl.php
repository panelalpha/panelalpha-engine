<?php

namespace App\Lib\Project;

use App\Models\User;
use App\System\Services\Webserver\PhpServer;

/**
 * OpenLiteSpeed reads only the rewrite rules of a `.htaccess`: AuthType/Require, Order/Deny/Allow and Satisfy are
 * dropped without a word, so a folder protected the Apache way would be served to everyone. OpenLiteSpeed has no
 * setting that makes it honour them, so the write says so instead.
 */
final class HtaccessAccessControl
{
    /** Lower-cased directive => how it is written, for the message. */
    private const DIRECTIVES = [
        'authtype' => 'AuthType',
        'authname' => 'AuthName',
        'authuserfile' => 'AuthUserFile',
        'authgroupfile' => 'AuthGroupFile',
        'authbasicprovider' => 'AuthBasicProvider',
        'require' => 'Require',
        'order' => 'Order',
        'deny' => 'Deny',
        'allow' => 'Allow',
        'satisfy' => 'Satisfy',
    ];

    /**
     * The access-control directives in $contents, each once, in the order they first appear; comments are skipped.
     *
     * @return list<string>
     */
    public static function directivesIn(string $contents): array
    {
        $found = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z]+)(?:\s|$)/', $line, $m) !== 1) {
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
     * What a write of $contents to the `.htaccess` at $path should warn about: nothing unless OpenLiteSpeed serves the
     * PHP sites ($phpWebserver, as Webserver::phpServingWebserver() names it) and this project is one of them.
     *
     * @return list<string>
     */
    public static function warnings(User $user, string $path, string $contents, string $phpWebserver): array
    {
        if (basename($path) !== '.htaccess' || $phpWebserver !== 'openlitespeed' || ! PhpServer::servesUser($user)) {
            return [];
        }
        $directives = self::directivesIn($contents);
        if ($directives === []) {
            return [];
        }

        return [
            'OpenLiteSpeed, the webserver of this engine\'s PHP sites, reads only the rewrite rules of .htaccess: '
            .implode(', ', $directives).' in this file are ignored, so they restrict nobody and the folder is served to '
            .'everyone. Protect the site with its site password protection or an IP access rule instead, or use the '
            .'apache PHP webserver.',
        ];
    }
}
