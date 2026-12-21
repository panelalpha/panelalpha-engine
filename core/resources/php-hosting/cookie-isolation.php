<?php

/**
 * Cookie isolation inside a classic project's PHP, for the webservers whose header operations cannot do it: a
 * neighbour's same-site request reaches the application without its cookies, and a Set-Cookie for a shared parent is
 * narrowed to the host. Both decisions are the nginx rules', over patterns the engine renders from the same scope.
 *
 * Runs on PHP 7.4 and later. Nothing here runs when the file is loaded: the generated prepend calls install().
 */

namespace PanelAlpha\CookieIsolation;

/** A cookie's Domain as the nginx filter compares it: unquoted, without its leading dot, lowercase. */
function normalisedDomain(string $value): string
{
    return strtolower((string) preg_replace(['/^"|"$/', '/^\./'], '', trim($value)));
}

/**
 * The Set-Cookie value with a Domain naming a shared parent replaced by the host, or dropped when there is no host.
 *
 * @param  list<string>  $sharedParents
 */
function scopedSetCookie(string $cookie, array $sharedParents, string $host): string
{
    return (string) preg_replace_callback(
        '/;\s*domain\s*=\s*"?([^";]*)"?/i',
        function (array $attribute) use ($sharedParents, $host): string {
            if (! in_array(normalisedDomain($attribute[1]), $sharedParents, true)) {
                return $attribute[0];
            }

            return $host === '' ? '' : '; Domain='.$host;
        },
        $cookie
    );
}

/**
 * @param  list<string>  $cookies
 * @param  list<string>  $sharedParents
 * @return list<string>
 */
function scopedSetCookies(array $cookies, array $sharedParents, string $host): array
{
    return array_map(
        function (string $cookie) use ($sharedParents, $host): string {
            return scopedSetCookie($cookie, $sharedParents, $host);
        },
        $cookies
    );
}

/**
 * The values of the Set-Cookie lines among "Name: value" headers.
 *
 * @param  list<string>  $headers
 * @return list<string>
 */
function setCookieValues(array $headers): array
{
    $values = [];
    foreach ($headers as $header) {
        if (strncasecmp($header, 'Set-Cookie:', 11) === 0) {
            $values[] = ltrim(substr($header, 11));
        }
    }

    return $values;
}

/**
 * Rewrites the response's Set-Cookie headers, all of them or none, just before PHP sends them.
 *
 * @param  list<string>  $sharedParents
 */
function narrowSetCookies(array $sharedParents, string $host): void
{
    $cookies = setCookieValues(headers_list());
    $scoped = scopedSetCookies($cookies, $sharedParents, $host);
    if ($scoped === $cookies) {
        return;
    }

    header_remove('Set-Cookie');
    foreach ($scoped as $cookie) {
        header('Set-Cookie: '.$cookie, false);
    }
}

/**
 * The request's host as nginx's $host has it: lowercase, without the port; empty when it is not a hostname.
 *
 * @param  array<string, mixed>  $server
 */
function requestHost(array $server): string
{
    $host = strtolower((string) ($server['HTTP_HOST'] ?? ''));
    $host = (string) preg_replace('/:\d+$/', '', $host);

    return preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host) === 1 ? $host : '';
}

/**
 * The host the request came from: the Origin's, else the Referer's, else nothing.
 *
 * @param  array<string, mixed>  $server
 */
function initiator(array $server): string
{
    $from = '';
    if (preg_match('~^https?://([^/?#:]+)~i', (string) ($server['HTTP_REFERER'] ?? ''), $match) === 1) {
        $from = $match[1];
    }
    if (preg_match('~^https?://([^/:]+)~i', (string) ($server['HTTP_ORIGIN'] ?? ''), $match) === 1) {
        $from = $match[1];
    }

    return $from;
}

/**
 * "shared|Sec-Fetch-Site|Sec-Fetch-Mode|method|initiator", the string nginx matches a neighbour's request in.
 *
 * @param  array<string, mixed>  $server
 */
function requestFields(array $server, string $exposedPattern): string
{
    return implode('|', [
        preg_match($exposedPattern, (string) ($server['HTTP_HOST'] ?? '')) === 1 ? '1' : '0',
        (string) ($server['HTTP_SEC_FETCH_SITE'] ?? ''),
        (string) ($server['HTTP_SEC_FETCH_MODE'] ?? ''),
        (string) ($server['REQUEST_METHOD'] ?? ''),
        initiator($server),
    ]);
}

/**
 * @param  array<string, mixed>  $server
 */
function isNeighbourRequest(array $server, string $exposedPattern, string $neighbourPattern): bool
{
    return preg_match($neighbourPattern, requestFields($server, $exposedPattern)) === 1;
}

/**
 * $_REQUEST as PHP builds it for $order, with the cookies left out.
 *
 * @param  array<array-key, mixed>  $get
 * @param  array<array-key, mixed>  $post
 * @return array<array-key, mixed>
 */
function requestVariables(string $order, array $get, array $post): array
{
    $request = [];
    foreach (str_split(strtoupper($order)) as $source) {
        if ($source === 'G') {
            $request = array_replace_recursive($request, $get);
        } elseif ($source === 'P') {
            $request = array_replace_recursive($request, $post);
        }
    }

    return $request;
}

function requestOrder(): string
{
    $order = (string) ini_get('request_order');

    return $order !== '' ? $order : (string) ini_get('variables_order');
}

/** What nginx hands PHP for a neighbour's request: an empty Cookie header, so no cookie, session id included. */
function clearRequestCookies(string $order): void
{
    $_COOKIE = [];
    $_SERVER['HTTP_COOKIE'] = '';
    if (stripos($order, 'C') !== false) {
        $_REQUEST = requestVariables($order, $_GET, $_POST);
    }
}

/**
 * The directories PHP reads a per-directory ini file in for the script, the document root first.
 *
 * @return list<string>
 */
function perDirectoryDirs(string $documentRoot, string $scriptFilename): array
{
    $root = rtrim($documentRoot, '/');
    $dir = rtrim(dirname($scriptFilename), '/');
    if ($root === '' || ($dir !== $root && strncmp($dir.'/', $root.'/', strlen($root) + 1) !== 0)) {
        return [$dir];
    }

    $dirs = [$root];
    $path = $root;
    $rest = trim(substr($dir, strlen($root)), '/');
    foreach ($rest === '' ? [] : explode('/', $rest) as $part) {
        $path .= '/'.$part;
        $dirs[] = $path;
    }

    return $dirs;
}

/**
 * The auto_prepend_file the deepest .user.ini of $dirs sets; null when none sets it.
 *
 * @param  list<string>  $dirs
 */
function userIniPrepend(array $dirs, string $filename): ?string
{
    $prepend = null;
    foreach ($filename === '' ? [] : $dirs as $dir) {
        $file = $dir.'/'.$filename;
        $settings = is_file($file) ? @parse_ini_file($file, false, INI_SCANNER_NORMAL) : false;
        if (is_array($settings) && array_key_exists('auto_prepend_file', $settings)) {
            $prepend = (string) $settings['auto_prepend_file'];
        }
    }

    return $prepend;
}

/**
 * The auto_prepend_file the deepest .htaccess of $dirs gives as a php_value; null when none gives it.
 *
 * @param  list<string>  $dirs
 */
function htaccessPrepend(array $dirs): ?string
{
    $prepend = null;
    foreach ($dirs as $dir) {
        $file = $dir.'/.htaccess';
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if (is_string($contents) && preg_match_all('/^[ \t]*php_value[ \t]+auto_prepend_file[ \t]+(?:"([^"]*)"|\'([^\']*)\'|(\S+))/mi', $contents, $matches, PREG_SET_ORDER) > 0) {
            $last = end($matches);
            $prepend = implode('', array_slice($last, 1));
        }
    }

    return $prepend === null || strtolower($prepend) !== 'none' ? $prepend : '';
}

/**
 * The prepend the project itself asks for, which the engine's own takes the place of: a .user.ini's, else a
 * .htaccess php_value, else php.ini's. Null when that is none, missing, or this file.
 */
function chosenPrepend(?string $userIni, ?string $htaccess, ?string $phpIni, string $self): ?string
{
    $chosen = $userIni ?? $htaccess ?? $phpIni ?? '';
    if ($chosen === '' || ! is_file($chosen)) {
        return null;
    }
    $real = realpath($chosen);

    return $real !== false && $real === realpath($self) ? null : $chosen;
}

/** chosenPrepend() for this request, worked out once. */
function chainedPrepend(string $self): ?string
{
    static $chained = [];
    if (! array_key_exists($self, $chained)) {
        $dirs = perDirectoryDirs((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $phpIni = get_cfg_var('auto_prepend_file');
        $chained[$self] = chosenPrepend(
            userIniPrepend($dirs, (string) ini_get('user_ini.filename')),
            htaccessPrepend($dirs),
            is_string($phpIni) ? $phpIni : null,
            $self
        );
    }

    return $chained[$self];
}

/**
 * @param  array{shared_parents: list<string>, exposed: ?string, neighbour: ?string}  $scope
 */
function install(array $scope): void
{
    if ($scope['exposed'] !== null && $scope['neighbour'] !== null && isNeighbourRequest($_SERVER, $scope['exposed'], $scope['neighbour'])) {
        clearRequestCookies(requestOrder());
    }
    if ($scope['shared_parents'] === []) {
        return;
    }

    $sharedParents = $scope['shared_parents'];
    $host = requestHost($_SERVER);
    header_register_callback(function () use ($sharedParents, $host): void {
        narrowSetCookies($sharedParents, $host);
    });
}
