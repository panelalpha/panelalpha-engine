<?php

namespace App\System\Privileged;

/** Commands in the engine's shared services, one method each, since every account depends on those containers. */
final class RootEngineServices
{
    public const LITESPEED_PASSWORD = 'PA_LITESPEED_ADMIN_PASSWORD';

    private const AREA = 'compose';

    private const LITESPEED_VERBS = ['restart', 'fullrestart', 'condrestart', 'status'];

    private const FTP_PASSWORD = 'PA_FTP_PASSWORD';

    public function __construct(private readonly string $file) {}

    /** @return list<string> */
    public function runningServices(): array
    {
        return $this->root('engineRunningServices', []);
    }

    /**
     * Each container of the engine's webservers (sites-http, sites-proxy, sites-backend), stopped ones too: one JSON
     * object a line with its service, state, health, start and finish times and com.panelalpha.* labels.
     *
     * @return list<string>
     */
    public function webserverContainers(): array
    {
        return $this->root('engineWebserverContainers', []);
    }

    /** @return list<string> */
    public function nginxConfigTest(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function apacheConfigTest(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function openTcpSockets(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function nginxReload(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** `nginx -t` in the internal nginx-proxy behind an edge server (`sites-proxy`). @return list<string> */
    public function proxyNginxConfigTest(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** The internal nginx-proxy's listeners, as `openTcpSockets()` gives the front's. @return list<string> */
    public function proxyOpenTcpSockets(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** The internal nginx-proxy's reload: one loopback listener, so it never moves a socket. @return list<string> */
    public function proxyNginxReload(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function proxyNginxVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function proxyModsecurityNginxCheck(string $testDir): array
    {
        return $this->root(__FUNCTION__, [Arguments::path($testDir)]);
    }

    /**
     * `nginx -v`, its line on stdout.
     *
     * @return list<string>
     */
    public function nginxVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function modsecurityNginxCheck(string $testDir): array
    {
        return $this->root(__FUNCTION__, [Arguments::path($testDir)]);
    }

    /** @return list<string> */
    public function modsecurityApacheCheck(string $testDir): array
    {
        return $this->root(__FUNCTION__, [Arguments::path($testDir)]);
    }

    /** @return list<string> */
    public function apacheGraceful(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function apacheRestart(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * The graceful restart of Apache as the shared PHP server behind nginx-proxy (`sites-backend`).
     *
     * @return list<string>
     */
    public function phpServerApacheGraceful(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function phpServerApacheRestart(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * nginx as the shared PHP server behind nginx-proxy (`sites-backend`): it listens on loopback only, so a
     * reload is all a change needs.
     *
     * @return list<string>
     */
    public function phpServerNginxReload(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * `lswsctrl` in (Open)LiteSpeed as the shared PHP server behind nginx-proxy (`sites-backend`).
     *
     * @return list<string>
     */
    public function phpServerLitespeedControl(string $verb): array
    {
        if (! in_array($verb, self::LITESPEED_VERBS, true)) {
            throw InvalidArgument::of('lswsctrl command', $verb);
        }

        return $this->root(__FUNCTION__, [$verb]);
    }

    /** `nginx -v` in nginx as the shared PHP server behind nginx-proxy (`sites-backend`). @return list<string> */
    public function phpServerNginxVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** `httpd -v` in Apache as the shared PHP server behind nginx-proxy (`sites-backend`). @return list<string> */
    public function phpServerApacheVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** (Open)LiteSpeed's VERSION file as the shared PHP server behind nginx-proxy (`sites-backend`). @return list<string> */
    public function phpServerLitespeedVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function apacheVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * `lswsctrl restart`, `fullrestart`, `condrestart` or `status`.
     *
     * @return list<string>
     */
    public function litespeedControl(string $verb): array
    {
        if (! in_array($verb, self::LITESPEED_VERBS, true)) {
            throw InvalidArgument::of('lswsctrl command', $verb);
        }

        return $this->root(__FUNCTION__, [$verb]);
    }

    /** @return list<string> */
    public function litespeedVersion(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function litespeedConfigTest(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * The password comes from PA_LITESPEED_ADMIN_PASSWORD in the caller's environment.
     *
     * @return list<string>
     */
    public function litespeedResetAdminPassword(): array
    {
        return Root::action(self::AREA, __FUNCTION__, [Arguments::path($this->file)], passing: [self::LITESPEED_PASSWORD]);
    }

    /** @return list<string> */
    public function eximUpdateConfig(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * Also stops a daemon the init script missed.
     *
     * @return list<string>
     */
    public function eximRestart(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * The broker refuses an address starting with `-`, which exim would read as an option.
     *
     * @return list<string>
     */
    public function eximSendTestEmail(string $email): array
    {
        return $this->root(__FUNCTION__, [$email]);
    }

    /**
     * `getent ahosts $host` in the mail container: what Exim, on the host's network and with the host's /etc/hosts,
     * connects to for that name.
     *
     * @return list<string>
     */
    public function eximResolveHost(string $host): array
    {
        return $this->root(__FUNCTION__, [$host]);
    }

    /** @return list<string> */
    public function sftpSyncLogins(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /**
     * Prints how many sessions were ended.
     *
     * @param  array<int, string>  $logins
     * @return list<string>
     */
    public function sftpKillSessions(array $logins): array
    {
        return $this->root(__FUNCTION__, array_values($logins));
    }

    /** @return list<string> */
    public function ftpTouchPasswordFile(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function ftpMakeDatabase(): array
    {
        return $this->root(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function ftpShowUser(string $user): array
    {
        return $this->root(__FUNCTION__, [$user]);
    }

    /**
     * An empty $quota clears it.
     *
     * @return list<string>
     */
    public function ftpSetQuota(string $user, string $quota): array
    {
        return $this->root(__FUNCTION__, [$user, $quota]);
    }

    /** @return list<string> */
    public function ftpDeleteUser(string $user): array
    {
        return $this->root(__FUNCTION__, [$user]);
    }

    /**
     * Puts `!` before the password hash of each login in the passwd file, or takes it away; the database is made
     * separately ({@see ftpMakeDatabase()}).
     *
     * @param  list<string>  $users
     * @return list<string>
     */
    public function ftpLockLogins(bool $locked, array $users): array
    {
        if ($users === []) {
            throw InvalidArgument::of('FTP logins', '');
        }

        return $this->root(__FUNCTION__, [$locked ? 'locked' : '', ...$users]);
    }

    /**
     * Ends every FTP session running as $uid and prints how many it ended. pure-ftpd names no login on a session, so
     * this is every session of the account's uid.
     *
     * @return list<string>
     */
    public function ftpKillSessions(int $uid): array
    {
        if ($uid < 1) {
            throw InvalidArgument::of('FTP session uid', (string) $uid);
        }

        return $this->root(__FUNCTION__, [(string) $uid]);
    }

    /**
     * The password comes from PA_FTP_PASSWORD in the caller's environment. An empty $quota sets none.
     *
     * @return list<string>
     */
    public function ftpAddUser(string $user, int $uid, int $gid, string $directory, string $quota): array
    {
        if ($uid < 1 || $gid < 1) {
            throw InvalidArgument::of('FTP account', $uid.':'.$gid);
        }

        return $this->withPassword(__FUNCTION__, [$user, (string) $uid, (string) $gid, $directory, $quota]);
    }

    /**
     * The password comes from PA_FTP_PASSWORD in the caller's environment.
     *
     * @return list<string>
     */
    public function ftpSetPassword(string $user): array
    {
        return $this->withPassword(__FUNCTION__, [$user]);
    }

    /**
     * Writes `/data/<md5 of $url>-desktop|mobile.json`. Chrome resolves only by $resolverRules.
     *
     * @return list<string>
     */
    public function lighthouseAudit(string $url, bool $desktop, string $resolverRules): array
    {
        return $this->root(__FUNCTION__, [$url, $desktop ? 'desktop' : '', $resolverRules]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function withPassword(string $action, array $values): array
    {
        return Root::action(self::AREA, $action, [Arguments::path($this->file), ...$values], passing: [self::FTP_PASSWORD]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function root(string $action, array $values): array
    {
        return Root::action(self::AREA, $action, [Arguments::path($this->file), ...$values]);
    }
}
