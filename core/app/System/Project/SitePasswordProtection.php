<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Integrations\Tunnels\Cloudflare;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\ProcessRunner;
use Illuminate\Support\Facades\Log;

/**
 * Per-project HTTP password gate for nginx-proxy vhosts: the encrypted password lives on User.details, and vhosts ask an
 * internal endpoint that takes Basic auth (any username) or a session cookie; SITE_PASSWORD_AUTH_MODE sets the host's UX.
 */
class SitePasswordProtection
{
    public const string COOKIE_NAME = 'pa_site_auth';

    public const string DETAIL_ENABLED = 'site_password_enabled';

    public const string DETAIL_HASH = 'site_password_hash';

    public const string DETAIL_VERSION = 'site_password_version';

    /** When set, Basic auth and the password form must name exactly this user; otherwise any username passes. */
    public const string DETAIL_USERNAME = 'site_password_username';

    public const int USERNAME_MAX_LENGTH = 64;

    /** Basic auth cannot carry a colon or a control character; the password form trims what a visitor types. */
    public const string USERNAME_REFUSED = '/[:\x00-\x1F\x7F]|^\s|\s$/';

    public const string MODE_CUSTOM = 'custom';

    /** The problem code of a password refused because nothing in front of the site would ask for it. */
    public const string NOT_ENFORCED = 'site_password_not_enforced';

    public const string MODE_BASIC = 'basic';

    /** Failed passwords of every site, for fail2ban's site-password jail. */
    private const string FAILED_PASSWORD_LOG = '/opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/site-password.log';

    public static function authMode(): string
    {
        $mode = strtolower(trim((string) config('env.SITE_PASSWORD_AUTH_MODE', self::MODE_CUSTOM)));
        if ($mode === '') {
            $mode = strtolower(trim((string) env('SITE_PASSWORD_AUTH_MODE', self::MODE_CUSTOM)));
        }

        return $mode === self::MODE_BASIC ? self::MODE_BASIC : self::MODE_CUSTOM;
    }

    public static function isEnabled(User $user): bool
    {
        $details = $user->getDetails();

        return ! empty($details[self::DETAIL_ENABLED])
            && is_string($details[self::DETAIL_HASH] ?? null)
            && $details[self::DETAIL_HASH] !== '';
    }

    public static function passwordHash(User $user): ?string
    {
        $hash = $user->getDetails()[self::DETAIL_HASH] ?? null;

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    public static function username(User $user): ?string
    {
        $username = $user->getDetails()[self::DETAIL_USERNAME] ?? null;

        return is_string($username) && $username !== '' ? $username : null;
    }

    /** A Basic auth user-id cannot hold a colon, and control characters would break the header. */
    public static function isValidUsername(string $username): bool
    {
        return $username !== ''
            && mb_strlen($username) <= self::USERNAME_MAX_LENGTH
            && preg_match(self::USERNAME_REFUSED, $username) !== 1;
    }

    public static function version(User $user): int
    {
        $version = $user->getDetails()[self::DETAIL_VERSION] ?? 1;

        return is_numeric($version) ? (int) $version : 1;
    }

    /**
     * bcrypt reads the first 72 bytes and ignores the rest, so a longer password was stored whole and every 72-byte
     * prefix of it opened the site; one past this is refused rather than silently cut.
     */
    public const PASSWORD_MAX_BYTES = 72;

    public const PASSWORD_TOO_LONG = 'The password must be at most '.self::PASSWORD_MAX_BYTES.' bytes (72 plain ASCII '
        .'characters, fewer with accented letters or emoji): the password check reads no further, so the rest would not count.';

    /** Whether the password, as it would be stored, is longer than bcrypt reads. */
    public static function passwordTooLong(string $password): bool
    {
        return strlen(self::normalizePassword($password)) > self::PASSWORD_MAX_BYTES;
    }

    /**
     * Set or replace the project site password and rebuild nginx-proxy vhosts. Without a username any username
     * passes, and one stored before is forgotten.
     */
    public static function set(User $user, string $password, ?string $username = null): void
    {
        $password = self::normalizePassword($password);
        if ($password === '') {
            throw new \InvalidArgumentException('Password must not be empty.');
        }
        if (str_contains($password, "\0")) {
            throw new \InvalidArgumentException('Password must not contain a NUL byte.');
        }
        if (self::passwordTooLong($password)) {
            throw new \InvalidArgumentException(self::PASSWORD_TOO_LONG);
        }
        if ($username !== null && ! self::isValidUsername($username)) {
            throw new \InvalidArgumentException('Username must be 1-'.self::USERNAME_MAX_LENGTH.' characters without a colon, control characters or spaces around it.');
        }
        self::refuseUnlessEnforced($user);

        $hash = password_hash($password, PASSWORD_BCRYPT);
        self::locked($user, static function () use ($user, $hash, $username): void {
            $version = self::version($user);
            if (self::isEnabled($user) || array_key_exists(self::DETAIL_VERSION, $user->getDetails())) {
                $version++;
            }

            $user->setDetails([
                self::DETAIL_ENABLED => true,
                self::DETAIL_HASH => $hash,
                self::DETAIL_VERSION => $version,
            ]);
            $details = $user->getDetails();
            if ($username === null) {
                unset($details[self::DETAIL_USERNAME]);
            } else {
                $details[self::DETAIL_USERNAME] = $username;
            }
            $user->details = $details;
            $user->save();

            self::enforce($user);
        });
    }

    public static function unset(User $user): void
    {
        self::locked($user, static function () use ($user): void {
            if (! self::isEnabled($user)) {
                return;
            }

            self::forgetPassword($user);
            $user->save();

            self::enforce($user);
        });
    }

    /**
     * The password shares the vhosts with the IP rules, so it takes {@see SiteProtectionLock}.
     *
     * @param  callable(): void  $change
     *
     * @throws ProblemException 409 `site_password_busy`
     */
    private static function locked(User $user, callable $change): void
    {
        SiteProtectionLock::run(
            $user,
            'password',
            'site_password_busy',
            "Another change of project '{$user->username}''s site protection is still being applied; try again.",
            $change,
        );
    }

    /**
     * Assigns the details directly: setDetails() merges, so it cannot remove keys. The version stays, so the next
     * password starts above it and a cookie signed before the removal never matches again.
     */
    private static function forgetPassword(User $user): void
    {
        $details = $user->getDetails();
        unset(
            $details[self::DETAIL_ENABLED],
            $details[self::DETAIL_HASH],
            $details[self::DETAIL_USERNAME],
        );
        $user->details = $details;
    }

    /** Rebuilds the vhosts and tunnel origins so the current password state applies. */
    private static function enforce(User $user): void
    {
        self::rebuildVhosts($user, 'Site password protection');
        self::syncTunnelOrigins($user);
        self::reclaimFrameworkCacheOwnership();
    }

    /** Whether the host proxy in front of this project applies its vhost gates (the password, the IP rules). */
    public static function enforcedFor(User $user): bool
    {
        return self::enforcedForTemplate($user->getTemplate());
    }

    /** {@see enforcedFor()} for a project of that template: `dind`, or null for a PHP hosting project. */
    public static function enforcedForTemplate(?string $template): bool
    {
        $webserver = (new System)->webserver();
        if ($webserver->getCurrentWebserver() === 'nginx-proxy') {
            return true;
        }

        // Behind an edge server the internal nginx-proxy still fronts the Docker projects.
        return $template === 'dind' && $webserver->isEdge();
    }

    /** @return list<string> the PHP hosting projects with a site password on, which only nginx-proxy asks for */
    public static function phpProjectsWithPassword(): array
    {
        return User::query()->orderBy('username')->get()
            ->filter(static fn (User $user): bool => $user->getTemplate() !== 'dind' && self::isEnabled($user))
            ->map(static fn (User $user): string => (string) $user->username)
            ->values()
            ->all();
    }

    /**
     * The edge server's own vhosts carry no password gate, so a password stored for a site it serves would be reported
     * on while anyone can open the site.
     *
     * @throws ProblemException 409 `site_password_not_enforced`
     */
    private static function refuseUnlessEnforced(User $user): void
    {
        if (self::enforcedFor($user)) {
            return;
        }

        $webserver = (new System)->webserver()->getCurrentWebserver();
        throw ProblemException::conflict(
            'password',
            self::NOT_ENFORCED,
            "The webserver in front of project '{$user->username}' is '{$webserver}', which does not apply site "
            .'passwords: only nginx-proxy does, and behind an edge server only for Docker projects. Choose nginx-proxy '
            .'as the proxy server to protect this site with a password.',
        );
    }

    public static function verifyPassword(User $user, string $password): bool
    {
        $hash = self::passwordHash($user);
        if ($hash === null) {
            return false;
        }

        return password_verify($password, $hash);
    }

    /** The password, and the username when the project has one. */
    public static function verifyCredentials(User $user, ?string $username, string $password): bool
    {
        $expected = self::username($user);
        if ($expected !== null && ($username === null || ! hash_equals($expected, $username))) {
            return false;
        }

        return self::verifyPassword($user, $password);
    }

    /**
     * Extract password from an Authorization: Basic header; the username is ignored and may be empty.
     */
    public static function passwordFromBasicHeader(?string $authorization): ?string
    {
        return self::credentialsFromBasicHeader($authorization)[1] ?? null;
    }

    /** Whether the header is a Basic one, readable or not: what the vhost logs as a failed attempt when it is refused. */
    public static function isBasicAttempt(?string $authorization): bool
    {
        return preg_match('/^\s*basic\s/i', (string) $authorization) === 1;
    }

    /**
     * @return array{0: string, 1: string}|null username and password of an Authorization: Basic header
     */
    public static function credentialsFromBasicHeader(?string $authorization): ?array
    {
        if ($authorization === null || $authorization === '') {
            return null;
        }
        if (! preg_match('/^\s*Basic\s+(\S+)\s*$/i', $authorization, $m)) {
            return null;
        }
        $decoded = base64_decode($m[1], true);
        if ($decoded === false) {
            return null;
        }
        $pos = strpos($decoded, ':');
        if ($pos === false) {
            return null;
        }

        return [substr($decoded, 0, $pos), substr($decoded, $pos + 1)];
    }

    public static function cookieValue(User $user): string
    {
        $version = self::version($user);

        return $version.'.'.self::cookieSignature($user, $version);
    }

    public static function cookieIsValid(User $user, ?string $cookie): bool
    {
        if ($cookie === null || $cookie === '' || ! self::isEnabled($user)) {
            return false;
        }
        $parts = explode('.', $cookie, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$versionPart, $sig] = $parts;
        if (! ctype_digit($versionPart) || (int) $versionPart !== self::version($user)) {
            return false;
        }

        return hash_equals(self::cookieSignature($user, (int) $versionPart), $sig);
    }

    private static function cookieSignature(User $user, int $version): string
    {
        $payload = implode('|', [
            $user->username,
            (string) $user->getKey(),
            (string) $version,
            self::passwordHash($user) ?? '',
        ]);

        return hash_hmac('sha256', $payload, self::cookieSigningKey());
    }

    /**
     * @return array{site_password_enabled: bool, site_password_auth_mode?: string, site_password_auth_request?: string, site_password_locations?: string}
     */
    public static function nginxTemplateVars(User $user): array
    {
        if (! self::isEnabled($user)) {
            return ['site_password_enabled' => false];
        }

        $mode = self::authMode();

        return [
            'site_password_enabled' => true,
            'site_password_auth_mode' => $mode,
            'site_password_auth_request' => "auth_request /_pa_site_auth;\n"
                .'            auth_request_set $pa_site_password_own_account $upstream_http_x_pa_site_own_account;'."\n"
                .'            error_page 401 = @pa_site_auth_fail;',
            'site_password_locations' => self::gateLocations($mode, $user->username),
        ];
    }

    /**
     * The gate's nginx locations. Only failed passwords are logged: the flag is set where an
     * auth failure ends, so the app's own 401s are never counted.
     */
    private static function gateLocations(string $mode, string $username): string
    {
        return self::gateLocationsTemplate(self::FAILED_PASSWORD_LOG, $mode, $username, self::authFailureBody($mode, $username));
    }

    private static function gateLocationsTemplate(string $log, string $mode, string $username, string $failBody): string
    {
        return <<<NGINX
    set \$pa_site_password_basic_failed 0;
    access_log {$log} site_password if=\$pa_site_password_basic_failed;
    access_log {$log} site_password if=\$pa_site_password_form_failed;
    location = /_pa_site_auth {
        internal;
        resolver 127.0.0.54 valid=30s;
        set \$enginehost core.shared-hosting.palocal;
        proxy_pass http://\$enginehost/api/internal/site-password/{$username}/check;
        proxy_pass_request_body off;
        proxy_set_header Content-Length "";
        proxy_set_header Authorization \$http_authorization;
        proxy_set_header Cookie \$http_cookie;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-PA-Auth-Mode {$mode};
    }
    location @pa_site_auth_fail {
        set \$pa_site_password_basic_failed \$pa_site_password_basic;
        if (\$pa_site_password_own_account = "1") {
            set \$pa_site_password_basic_failed 0;
        }
        {$failBody}
    }
    location = /_pa_site_password {
        resolver 127.0.0.54 valid=30s;
        set \$enginehost core.shared-hosting.palocal;
        proxy_pass http://\$enginehost/api/internal/site-password/{$username}/login;
        proxy_set_header Host \$host;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Real-IP \$remote_addr;
    }
NGINX;
    }

    /** What a failed check answers: a Basic challenge, or the engine's password form. */
    private static function authFailureBody(string $mode, string $username): string
    {
        if ($mode === self::MODE_BASIC) {
            return "add_header WWW-Authenticate 'Basic realm=\"Protected\"' always;\n"
                .'        return 401;';
        }

        return "resolver 127.0.0.54 valid=30s;\n"
            ."        set \$enginehost core.shared-hosting.palocal;\n"
            ."        proxy_pass http://\$enginehost/api/internal/site-password/{$username}/gate;\n"
            ."        proxy_set_header Host \$host;\n"
            ."        proxy_set_header X-Forwarded-Proto \$scheme;\n"
            ."        proxy_set_header X-Original-URI \$request_uri;\n"
            ."        proxy_set_header X-Real-IP \$remote_addr;\n"
            ."        proxy_method GET;\n"
            ."        proxy_pass_request_body off;\n"
            .'        proxy_set_header Content-Length "";';
    }

    /** Rewrites every vhost of the project and reloads the proxy, so a gate change applies before the call answers. */
    public static function rebuildVhosts(User $user, string $what): void
    {
        $system = new System;
        $webserver = $system->webserver()->getCurrentWebserver();
        if ($webserver !== 'nginx-proxy') {
            Log::warning(
                "{$what} is configured for project '{$user->username}', "
                ."but webserver is '{$webserver}' (only nginx-proxy enforces it)."
            );
        }

        $user->loadMissing('domains');
        foreach ($user->domains as $domain) {
            $domain->projectDomain()->rebuild();
        }
        self::reloadWebserver($system, $webserver);
    }

    /**
     * nginx-proxy is reloaded before the change answers, so a site reported protected already asks for the password;
     * behind an edge server that is the internal one, which holds the Docker projects' gates.
     */
    private static function reloadWebserver(System $system, string $webserver): void
    {
        $webservers = $system->webserver();
        if ($webserver === 'nginx-proxy') {
            $webservers->reloadRouting();

            return;
        }
        $webservers->internalProxyDriver()?->reloadRouting();
        $webservers->scheduleWebserverReloadInBackground();
    }

    /**
     * Cloudflare tunnels bypass host nginx; while a vhost gate is on, the origin
     * hairpins through the host proxy so the same gate applies.
     */
    public static function syncTunnelOrigins(User $user): void
    {
        if ($user->getTemplate() !== 'dind') {
            return;
        }
        if (! Tunnel::projectHasCloudflareTunnels($user)) {
            return;
        }

        try {
            $user->loadMissing('domains');
            foreach ($user->domains as $domain) {
                Cloudflare::syncFromProxyRules($user, $domain);
            }
        } catch (\Throwable $e) {
            Log::warning(
                "Failed to sync Cloudflare tunnel origins after a site gate change for {$user->username}: "
                .$e->getMessage()
            );
        }
    }

    /**
     * Hands the framework cache back to www-data when running as root: the gate's login throttle
     * lives there, and root-owned shards make php-fpm 500 on POST /_pa_site_password.
     *
     * @param  ?int  $euid  override for tests (null = posix_geteuid / treat as non-root)
     * @param  ?ProcessRunner  $runner  override for tests
     */
    public static function reclaimFrameworkCacheOwnership(?int $euid = null, ?ProcessRunner $runner = null): void
    {
        $euid ??= function_exists('posix_geteuid') ? posix_geteuid() : 1;
        if ($euid !== 0) {
            return;
        }

        $path = storage_path('framework/cache');
        if ($path === '' || $path === '/' || ! is_dir($path)) {
            return;
        }

        try {
            ($runner ?? new System)->runProcess(Privileged::files()->changeOwnerRecursively('www-data:www-data', $path));
        } catch (\Throwable $e) {
            Log::warning(
                'Could not reclaim framework cache ownership for site-password gate: '.$e->getMessage()
            );
        }
    }

    /** Strips only the trailing newline a CLI prompt leaves; spaces are part of the password. */
    private static function normalizePassword(string $password): string
    {
        return preg_replace("/\r\n$|\n$|\r$/", '', $password) ?? $password;
    }

    private static function cookieSigningKey(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        }

        return $key !== '' ? $key : 'pa-site-password';
    }
}
