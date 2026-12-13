<?php

namespace App\System\Services\Webserver;

use App\Lib\Domains\NamingZones;
use App\Models\Domain;
use App\Models\User;

/**
 * Under a shared zone a shared parent's cookie is narrowed to the host, and a neighbour's
 * same-site request reaches the app without cookies unless it is a top-level GET.
 */
final class CookieIsolation
{
    /**
     * nginx reads a quoted parameter into a 4 KB buffer and refuses a longer one ("too long parameter"), which fails
     * `nginx -t` for every site on the host; a pattern is kept well under that, with room for the directive around it.
     */
    public const MAX_PATTERN_LENGTH = 3000;

    /** neighbourRequestPattern() over the own-name flag: "1" when the initiator is one of the project's own names. */
    private const NEIGHBOUR_FLAG_PATTERN = '^1\|same-site\|(?!navigate\|(?:GET|HEAD)\|)[^|]*\|[^|]*\|0$';

    /**
     * @return array{cookie_isolation_server: ?string, cookie_isolation_location: ?string, cookie_isolation_grpc: ?string, cookie_isolation_phpmyadmin: ?string}
     */
    public static function forDomain(Domain $domain, User $user, bool $behindFront): array
    {
        return self::directives(CookieScope::forDomain($domain, $user, $behindFront));
    }

    /**
     * @param  list<string>  $vhostNames  every name the vhost answers to, its tunnels' included
     * @param  list<string>  $projectNames  every name the project owns
     * @return array{cookie_isolation_server: ?string, cookie_isolation_location: ?string, cookie_isolation_grpc: ?string, cookie_isolation_phpmyadmin: ?string}
     */
    public static function templateVars(NamingZones $zones, array $vhostNames, array $projectNames, bool $behindFront): array
    {
        return self::directives(CookieScope::of($zones, $vhostNames, $projectNames, $behindFront));
    }

    /**
     * @return array{cookie_isolation_server: ?string, cookie_isolation_location: ?string, cookie_isolation_grpc: ?string, cookie_isolation_phpmyadmin: ?string}
     */
    public static function directives(CookieScope $scope): array
    {
        $gated = $scope->gated();

        return [
            'cookie_isolation_server' => $gated ? self::serverDirectives($scope->exposed, $scope->own, $scope->behindFront) : null,
            'cookie_isolation_location' => self::locationDirectives($scope->sharedParents, $gated),
            'cookie_isolation_grpc' => $gated ? 'grpc_set_header Cookie $pa_cookie;' : null,
            'cookie_isolation_phpmyadmin' => $gated ? 'proxy_set_header Cookie $pa_cookie;' : null,
        ];
    }

    /**
     * Sets $pa_cookie to the Cookie header, or to nothing for a neighbour's request.
     *
     * @param  list<string>  $exposed
     * @param  list<string>  $own
     */
    private static function serverDirectives(array $exposed, array $own, bool $behindFront): string
    {
        return implode("\n", [
            ...self::initiatorDirectives(),
            'set $pa_cookie_shared 0;',
            ...self::ifAnyNameMatches('$host', $exposed, 'set $pa_cookie_shared 1;'),
            ...($behindFront ? self::frontDirectives() : []),
            ...self::neighbourDirectives($own),
        ]);
    }

    /**
     * Empties $pa_cookie for a neighbour's request. A project with many names gets its own-name check as flags set
     * a chunk of names at a time, since one pattern over all of them is a parameter nginx refuses to read.
     *
     * @param  list<string>  $own
     * @return list<string>
     */
    private static function neighbourDirectives(array $own): array
    {
        $pattern = self::neighbourRequestPattern($own);
        if (strlen($pattern) <= self::MAX_PATTERN_LENGTH) {
            return [
                'set $pa_cookie_request "$pa_cookie_shared|$http_sec_fetch_site|$http_sec_fetch_mode|$request_method|$pa_cookie_from";',
                'set $pa_cookie $http_cookie;',
                ...self::ifDirective('$pa_cookie_request ~* "'.$pattern.'"', 'set $pa_cookie "";'),
            ];
        }

        return [
            'set $pa_cookie_own 0;',
            ...self::ifAnyNameMatches('$pa_cookie_from', $own, 'set $pa_cookie_own 1;'),
            'set $pa_cookie_request "$pa_cookie_shared|$http_sec_fetch_site|$http_sec_fetch_mode|$request_method|$pa_cookie_own";',
            'set $pa_cookie $http_cookie;',
            ...self::ifDirective('$pa_cookie_request ~* "'.self::NEIGHBOUR_FLAG_PATTERN.'"', 'set $pa_cookie "";'),
        ];
    }

    /**
     * `if ($variable ~* "^(?:names)$") { $then }`, one block per chunk of names short enough for nginx to read.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function ifAnyNameMatches(string $variable, array $names, string $then): array
    {
        $lines = [];
        foreach (self::chunks($names) as $chunk) {
            $lines = [...$lines, ...self::ifDirective($variable.' ~* "^'.self::alternation($chunk).'$"', $then)];
        }

        return $lines;
    }

    /**
     * The names in order, cut so that each chunk's alternation stays within MAX_PATTERN_LENGTH.
     *
     * @param  list<string>  $names
     * @return list<list<string>>
     */
    public static function chunks(array $names): array
    {
        $chunks = [];
        $chunk = [];
        foreach ($names as $name) {
            if ($chunk !== [] && strlen(self::alternation([...$chunk, $name])) > self::MAX_PATTERN_LENGTH) {
                $chunks[] = $chunk;
                $chunk = [];
            }
            $chunk[] = $name;
        }
        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * The host the request came from: the Origin, else the Referer, else nothing.
     *
     * @return list<string>
     */
    private static function initiatorDirectives(): array
    {
        return [
            'set $pa_cookie_from "";',
            ...self::ifDirective('$http_referer ~* "^https?://([^/?#:]+)"', 'set $pa_cookie_from $1;'),
            ...self::ifDirective('$http_origin ~* "^https?://([^/:]+)"', 'set $pa_cookie_from $1;'),
        ];
    }

    /**
     * The front only forwards *.panelalpha.online names, previews of custom domains included;
     * realip moves the address only for a request that came through it.
     *
     * @return list<string>
     */
    private static function frontDirectives(): array
    {
        return [
            'set $pa_cookie_peer "$realip_remote_addr|$remote_addr";',
            ...self::ifDirective('$pa_cookie_peer !~ "^(.*)\|\1$"', 'set $pa_cookie_shared 1;'),
        ];
    }

    /**
     * Matches "shared|same-site|mode|method|initiator" for anything but a top-level GET or HEAD,
     * from a host that is not one of $own.
     *
     * @param  list<string>  $own
     */
    public static function neighbourRequestPattern(array $own): string
    {
        return '^1\|same-site\|(?!navigate\|(?:GET|HEAD)\|)[^|]*\|[^|]*\|(?!'.self::alternation($own).'$)';
    }

    /**
     * @param  list<string>  $sharedParents
     */
    private static function locationDirectives(array $sharedParents, bool $gated): ?string
    {
        $lines = [];
        if ($sharedParents !== []) {
            $lines[] = 'proxy_cookie_domain "~(?i)^\.?'.self::alternation($sharedParents).'$" $host;';
        }
        if ($gated) {
            $lines[] = 'proxy_set_header Cookie $pa_cookie;';
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function ifDirective(string $condition, string $then): array
    {
        return ['if ('.$condition.') {', '    '.$then, '}'];
    }

    /**
     * @param  list<string>  $names  hostnames, so only the dots need escaping
     */
    public static function alternation(array $names): string
    {
        return '(?:'.implode('|', array_map(static fn (string $name): string => str_replace('.', '\.', $name), $names)).')';
    }
}
