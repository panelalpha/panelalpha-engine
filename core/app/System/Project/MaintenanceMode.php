<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User;
use App\System;
use App\System\Firewall\FirewallRule;
use App\System\Privileged;
use App\System\Services\Webserver;
use App\System\Services\Webserver\VhostLock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Whole-project maintenance at nginx-proxy: the containers keep running and the proxy answers 503 with a static
 * page for every domain until the window ends. State lives in User.details and the page is a plain file, so nginx
 * never interpolates tenant HTML. Behind a customer's edge server this covers Docker projects only, since the edge
 * serves PHP sites itself.
 */
class MaintenanceMode
{
    public const string COOKIE_NAME = 'pa_maintenance_bypass';

    public const int MAX_PAGE_BYTES = 262144;

    public const int DEFAULT_RETRY_AFTER = 3600;

    public const int MIN_RETRY_AFTER = 60;

    public const int MAX_RETRY_AFTER = 86400;

    public const int MAX_BYPASS_IPS = 100;

    private const string WEBSERVER = 'nginx-proxy';

    private const string PAGE_DIR = '/webserver-config/maintenance';

    private const string DETAIL_ENABLED = 'maintenance_enabled';

    private const string DETAIL_PAGE_HTML = 'maintenance_page_html';

    private const string DETAIL_RETRY_AFTER = 'maintenance_retry_after';

    private const string DETAIL_BYPASS_IPS = 'maintenance_bypass_ips';

    private const string DETAIL_BYPASS_VERSION = 'maintenance_bypass_version';

    private const string DETAIL_STARTED_AT = 'maintenance_started_at';

    private const string DETAIL_ENDS_AT = 'maintenance_ends_at';

    private const string DEFAULT_PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        .'<meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Maintenance</title></head><body><h1>Maintenance</h1>'
        .'<p>This site is being updated. Please try again shortly.</p></body></html>';

    public static function isEnabled(User $user): bool
    {
        return (bool) ($user->getDetails()[self::DETAIL_ENABLED] ?? false);
    }

    /**
     * The public state of the feature, without the bypass signing version.
     *
     * @return array{
     *   enabled: bool,
     *   page_html: ?string,
     *   retry_after_seconds: int,
     *   bypass_ips: list<string>,
     *   has_bypass_cookie: bool,
     *   started_at: ?string,
     *   ends_at: ?string
     * }
     */
    public static function config(User $user): array
    {
        $state = self::state($user);

        return [
            'enabled' => $state['enabled'],
            'page_html' => $state['page_html'],
            'retry_after_seconds' => $state['retry_after_seconds'],
            'bypass_ips' => $state['bypass_ips'],
            'has_bypass_cookie' => $state['bypass_version'] > 0,
            'started_at' => $state['started_at'],
            'ends_at' => $state['ends_at'],
        ];
    }

    /**
     * Turn maintenance on, or replace the settings of a running window.
     *
     * @param  array{
     *   enabled?: bool,
     *   page_html?: ?string,
     *   retry_after_seconds?: int,
     *   bypass_ips?: list<string>,
     *   ends_at?: ?string,
     *   rotate_bypass_token?: bool
     * }  $settings
     * @return bool whether the webserver reloaded now rather than in the background
     */
    public static function enable(User $user, array $settings, ?System $system = null): bool
    {
        $system = self::system($system);
        if (! self::flag($settings['enabled'] ?? true)) {
            return self::disable($user, $system);
        }

        self::assertSupported($system, $user);

        return self::locked($user, static function () use ($system, $user, $settings): bool {
            $previous = self::state($user);
            $state = self::nextState($user, $settings);
            self::writePage($system, $user, $state);

            try {
                return self::applyToVhosts($system, $user, static fn () => self::store($user, $state));
            } catch (Throwable $e) {
                self::restore($system, $user, $previous);

                throw $e;
            }
        });
    }

    /**
     * @return bool whether the webserver reloaded now rather than in the background
     */
    public static function disable(User $user, ?System $system = null): bool
    {
        $system = self::system($system);

        return self::locked($user, static fn (): bool => self::end($system, $user));
    }

    /**
     * Ends the window if its ends_at has passed in the state stored once the lock is held, so an extension that
     * landed after the caller read the project is not undone.
     *
     * @return bool whether the window ended
     */
    public static function endIfExpired(User $user, ?System $system = null): bool
    {
        $system = self::system($system);

        return self::locked($user, static function () use ($system, $user): bool {
            if (! self::isEnabled($user) || ! self::hasExpired($user)) {
                return false;
            }
            self::end($system, $user);

            return true;
        });
    }

    /**
     * The page file is removed only once the vhosts stop naming it, so a failed render or reload never leaves nginx
     * pointing at a missing file.
     */
    private static function end(System $system, User $user): bool
    {
        if (! self::isEnabled($user)) {
            return true;
        }

        $previous = self::state($user);
        try {
            $reloaded = self::applyToVhosts($system, $user, static fn () => self::forget($user));
        } catch (Throwable $e) {
            self::restore($system, $user, $previous);

            throw $e;
        }
        self::removePage($system, $user);

        return $reloaded;
    }

    /**
     * Puts back the window a change could not apply, so the stored state is the one nginx still serves and the
     * scheduled expiry selects the project again on its next run. The page stays while a vhost may still name it.
     *
     * @param  array<string, mixed>  $previous  {@see state()} as it was before the change
     */
    private static function restore(System $system, User $user, array $previous): void
    {
        try {
            self::applyToVhosts($system, $user, static function () use ($system, $user, $previous): void {
                if ($previous['enabled']) {
                    self::writePage($system, $user, $previous);
                    self::store($user, $previous);
                } else {
                    self::forget($user);
                }
            });
            if (! $previous['enabled']) {
                self::removePage($system, $user);
            }
        } catch (Throwable $e) {
            Log::warning("Could not put back the maintenance state of project '{$user->username}' after a change failed: {$e->getMessage()}");
        }
    }

    /**
     * The request rule is `boolean`, which accepts 1 and "1" without casting them: compared with `=== true`, a 1
     * turned maintenance off and a rotation asked with 1 kept the old cookie.
     */
    private static function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * Maintenance shares the project's vhosts with its site password and IP rules, so it takes the same lock.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private static function locked(User $user, callable $change): mixed
    {
        return SiteProtectionLock::run(
            $user,
            'maintenance',
            'maintenance_busy',
            "Another maintenance or site protection change of project '{$user->username}' is still being applied; try again.",
            $change,
        );
    }

    /**
     * Stores the change, renders the project's own vhosts in every webserver that has them and reloads, so the page
     * shows (or goes) before the call answers. A Cloudflare tunnel reaches the container past the proxy, so its
     * origin follows. The vhost lock is held from the store to the reload, so a concurrent render cannot write
     * back a vhost read before the change.
     *
     * @param  callable(): void  $store
     * @return bool whether the webserver reloaded now rather than in the background
     */
    private static function applyToVhosts(System $system, User $user, callable $store): bool
    {
        $reloaded = VhostLock::run(static function () use ($system, $user, $store): bool {
            $store();
            $webserver = $system->webserver();
            $user->loadMissing('domains');
            foreach ($user->domains as $domain) {
                $webserver->rebuildDomainConfig($domain);
            }

            return $system->reloadWebserver();
        });
        SitePasswordProtection::syncTunnelOrigins($user);

        return $reloaded;
    }

    /**
     * The details a copy of $source starts with while $source is in a window that has not ended: the same page, Retry-After,
     * bypass addresses and end. The window starts anew, so the copy's bypass cookie is its own.
     *
     * @return array<string, mixed>
     */
    public static function forCopy(User $source, ?DateTimeInterface $now = null): array
    {
        $state = self::state($source);
        if (! $state['enabled'] || self::hasExpired($source, $now)) {
            return [];
        }

        return [
            self::DETAIL_ENABLED => true,
            self::DETAIL_PAGE_HTML => $state['page_html'],
            self::DETAIL_RETRY_AFTER => $state['retry_after_seconds'],
            self::DETAIL_BYPASS_IPS => $state['bypass_ips'],
            self::DETAIL_BYPASS_VERSION => 1,
            self::DETAIL_STARTED_AT => CarbonImmutable::instance($now ?? CarbonImmutable::now())->toIso8601String(),
            self::DETAIL_ENDS_AT => $state['ends_at'],
        ];
    }

    /** A copy given its source's window ({@see forCopy()}) needs the page file its vhosts name before they are written. */
    public static function writePageOfCopy(User $copy, ?System $system = null): void
    {
        $state = self::state($copy);
        if ($state['enabled']) {
            self::writePage(self::system($system), $copy, $state);
        }
    }

    public static function hasExpired(User $user, ?DateTimeInterface $now = null): bool
    {
        $endsAt = self::state($user)['ends_at'];
        if ($endsAt === null) {
            return false;
        }

        return CarbonImmutable::parse($endsAt)->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }

    public static function cookieValue(User $user): ?string
    {
        $state = self::state($user);
        if (! $state['enabled'] || $state['bypass_version'] < 1) {
            return null;
        }

        return self::signature($user, $state);
    }

    public static function bypassUrl(User $user): ?string
    {
        $domain = $user->getMainDomain();
        $cookie = self::cookieValue($user);
        if ($domain === null || $cookie === null) {
            return null;
        }

        $scheme = $domain->sslEnabled() ? 'https' : 'http';

        return "{$scheme}://{$domain->domain}/?pa_bypass={$cookie}";
    }

    /**
     * Template variables for NginxProxy::domainTemplateVars(); null while the project is not in maintenance.
     *
     * @return ?array{
     *   page: string,
     *   retry_after_seconds: int,
     *   bypass_ips: list<string>,
     *   cookie: ?string,
     *   geo_var: ?string
     * }
     */
    public static function templateVars(User $user, string $domainName): ?array
    {
        $state = self::state($user);
        if (! $state['enabled']) {
            return null;
        }

        return [
            'page' => self::pageUri($user),
            'retry_after_seconds' => $state['retry_after_seconds'],
            'bypass_ips' => $state['bypass_ips'],
            'cookie' => self::signatureFor($user, $state),
            'geo_var' => $state['bypass_ips'] === [] ? null : self::geoVariable($user, $domainName),
        ];
    }

    /**
     * @return array{
     *   enabled: bool,
     *   page_html: ?string,
     *   retry_after_seconds: int,
     *   bypass_ips: list<string>,
     *   bypass_version: int,
     *   started_at: ?string,
     *   ends_at: ?string
     * }
     */
    private static function state(User $user): array
    {
        $details = $user->getDetails();
        $retryAfter = $details[self::DETAIL_RETRY_AFTER] ?? self::DEFAULT_RETRY_AFTER;
        $bypassIps = $details[self::DETAIL_BYPASS_IPS] ?? [];
        $bypassVersion = $details[self::DETAIL_BYPASS_VERSION] ?? 0;

        return [
            'enabled' => (bool) ($details[self::DETAIL_ENABLED] ?? false),
            'page_html' => is_string($details[self::DETAIL_PAGE_HTML] ?? null)
                ? $details[self::DETAIL_PAGE_HTML]
                : null,
            'retry_after_seconds' => is_numeric($retryAfter) ? (int) $retryAfter : self::DEFAULT_RETRY_AFTER,
            'bypass_ips' => is_array($bypassIps) ? array_values(array_filter($bypassIps, 'is_string')) : [],
            'bypass_version' => is_numeric($bypassVersion) ? (int) $bypassVersion : 0,
            'started_at' => is_string($details[self::DETAIL_STARTED_AT] ?? null)
                ? $details[self::DETAIL_STARTED_AT]
                : null,
            'ends_at' => is_string($details[self::DETAIL_ENDS_AT] ?? null)
                ? $details[self::DETAIL_ENDS_AT]
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function nextState(User $user, array $settings): array
    {
        $current = self::state($user);
        $now = CarbonImmutable::now();

        $startedAt = $current['enabled'] && $current['started_at'] !== null
            ? $current['started_at']
            : $now->toIso8601String();

        $endsAt = array_key_exists('ends_at', $settings)
            ? self::normalizeEndsAt($settings['ends_at'], $now)
            : $current['ends_at'];
        $pageHtml = array_key_exists('page_html', $settings) ? $settings['page_html'] : $current['page_html'];
        $retryAfter = array_key_exists('retry_after_seconds', $settings)
            ? $settings['retry_after_seconds']
            : ($current['enabled'] ? $current['retry_after_seconds'] : self::DEFAULT_RETRY_AFTER);
        $bypassIps = array_key_exists('bypass_ips', $settings) ? $settings['bypass_ips'] : $current['bypass_ips'];

        return [
            'enabled' => true,
            'page_html' => self::normalizePage($pageHtml),
            'retry_after_seconds' => self::normalizeRetryAfter($retryAfter),
            'bypass_ips' => self::normalizeBypassIps($bypassIps),
            'bypass_version' => self::nextBypassVersion($current, $settings),
            'started_at' => $startedAt,
            'ends_at' => $endsAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $settings
     */
    private static function nextBypassVersion(array $current, array $settings): int
    {
        if (! $current['enabled']) {
            return 1;
        }

        $version = max(1, $current['bypass_version']);

        return self::flag($settings['rotate_bypass_token'] ?? false) ? $version + 1 : $version;
    }

    private static function normalizePage(mixed $page): ?string
    {
        if ($page === null || $page === '') {
            return null;
        }
        if (! is_string($page)) {
            throw new \InvalidArgumentException('The maintenance page must be HTML text.');
        }
        if (strlen($page) > self::MAX_PAGE_BYTES) {
            throw new \InvalidArgumentException('The maintenance page is larger than '.self::MAX_PAGE_BYTES.' bytes.');
        }

        return $page;
    }

    private static function normalizeRetryAfter(mixed $seconds): int
    {
        if (! is_numeric($seconds)) {
            throw new \InvalidArgumentException('retry_after_seconds must be a number.');
        }

        $seconds = (int) $seconds;
        if ($seconds < self::MIN_RETRY_AFTER || $seconds > self::MAX_RETRY_AFTER) {
            throw new \InvalidArgumentException(
                'retry_after_seconds must be between '.self::MIN_RETRY_AFTER.' and '.self::MAX_RETRY_AFTER.'.'
            );
        }

        return $seconds;
    }

    /**
     * @return list<string>
     */
    private static function normalizeBypassIps(mixed $ips): array
    {
        if (! is_array($ips)) {
            throw new \InvalidArgumentException('bypass_ips must be a list of addresses.');
        }
        if (count($ips) > self::MAX_BYPASS_IPS) {
            throw new \InvalidArgumentException('bypass_ips may hold at most '.self::MAX_BYPASS_IPS.' addresses.');
        }

        $normalized = [];
        foreach ($ips as $ip) {
            if (! is_string($ip)) {
                throw new \InvalidArgumentException('Every bypass address must be a string.');
            }
            $ip = trim($ip);
            if (! self::isBypassAddress($ip)) {
                throw new \InvalidArgumentException("'{$ip}' is not a usable bypass address.");
            }
            $normalized[] = FirewallRule::normalizeAddress($ip);
        }

        return array_values(array_unique($normalized));
    }

    public static function isBypassAddress(string $address): bool
    {
        return FirewallRule::isAddress($address) && ! self::coversEverything($address);
    }

    private static function coversEverything(string $address): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $address, 2), 2, null);
        if ($prefix === null) {
            return false;
        }

        return (int) $prefix === 0
            && (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false);
    }

    private static function normalizeEndsAt(mixed $endsAt, CarbonImmutable $now): ?string
    {
        if ($endsAt === null || $endsAt === '') {
            return null;
        }
        if (! is_string($endsAt)) {
            throw new \InvalidArgumentException('ends_at must be an ISO 8601 time.');
        }

        $parsed = CarbonImmutable::parse($endsAt);
        if ($parsed->lessThanOrEqualTo($now)) {
            throw new \InvalidArgumentException('ends_at must be in the future.');
        }

        return $parsed->toIso8601String();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function writePage(System $system, User $user, array $state): void
    {
        $html = is_string($state['page_html']) && $state['page_html'] !== ''
            ? $state['page_html']
            : self::DEFAULT_PAGE;

        $system->filesystem()->writeFileReplacingPath(self::pagePath($system, $user), $html, null, '0644');
    }

    /**
     * The page lives in the engine's own directory, not in the home that goes with a deleted project, so the delete
     * removes it here; it exists exactly while the window is on.
     */
    public static function removePageOfDeletedProject(User $user, ?System $system = null): void
    {
        if (self::isEnabled($user)) {
            self::removePage(self::system($system), $user);
        }
    }

    private static function removePage(System $system, User $user): void
    {
        $system->exec(Privileged::files()->removeIfExists(self::pagePath($system, $user)));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function store(User $user, array $state): void
    {
        $user->setDetails([
            self::DETAIL_ENABLED => $state['enabled'],
            self::DETAIL_PAGE_HTML => $state['page_html'],
            self::DETAIL_RETRY_AFTER => $state['retry_after_seconds'],
            self::DETAIL_BYPASS_IPS => $state['bypass_ips'],
            self::DETAIL_BYPASS_VERSION => $state['bypass_version'],
            self::DETAIL_STARTED_AT => $state['started_at'],
            self::DETAIL_ENDS_AT => $state['ends_at'],
        ]);
        $user->save();
    }

    private static function forget(User $user): void
    {
        $details = $user->getDetails();
        foreach ([
            self::DETAIL_ENABLED,
            self::DETAIL_PAGE_HTML,
            self::DETAIL_RETRY_AFTER,
            self::DETAIL_BYPASS_IPS,
            self::DETAIL_BYPASS_VERSION,
            self::DETAIL_STARTED_AT,
            self::DETAIL_ENDS_AT,
        ] as $key) {
            unset($details[$key]);
        }

        $user->details = $details;
        $user->save();
    }

    private static function assertSupported(System $system, User $user): void
    {
        $webserver = $system->webserver();
        try {
            $front = $webserver->getCurrentWebserver();
        } catch (Throwable) {
            $front = 'unknown';
        }
        if ($front === self::WEBSERVER) {
            return;
        }

        $isDocker = $user->getTemplate() === 'dind';
        if ($isDocker && self::isEdge($webserver)) {
            return;
        }

        throw ProblemException::conflict(
            'maintenance',
            'unsupported_webserver',
            $isDocker || ! self::isEdge($webserver)
                ? "Maintenance mode needs nginx-proxy in front of the site; this engine uses '{$front}'."
                : "Maintenance mode needs nginx-proxy in front of the site; '{$front}' at the edge serves this PHP site itself."
        );
    }

    private static function isEdge(Webserver $webserver): bool
    {
        try {
            return $webserver->isEdge();
        } catch (Throwable) {
            return false;
        }
    }

    private static function pageUri(User $user): string
    {
        return '/maintenance/'.$user->username.'.html';
    }

    private static function pagePath(System $system, User $user): string
    {
        return $system->engineDirPath().self::PAGE_DIR.'/'.$user->username.'.html';
    }

    private static function geoVariable(User $user, string $domainName): string
    {
        return 'pa_maint_geo_'.substr(hash('sha256', $user->username.'|'.$domainName), 0, 16);
    }

    /**
     * The cookie is an HMAC over state already stored, so no bypass secret is
     * kept beside it and a rebuild can render the same one again.
     *
     * @param  array<string, mixed>  $state
     */
    private static function signature(User $user, array $state): string
    {
        $payload = implode('|', [
            $user->username,
            (string) $state['bypass_version'],
            (string) $state['started_at'],
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function signatureFor(User $user, array $state): ?string
    {
        return $state['enabled'] && $state['bypass_version'] > 0
            ? self::signature($user, $state)
            : null;
    }

    private static function system(?System $system): System
    {
        return $system ?? app(System::class);
    }
}
