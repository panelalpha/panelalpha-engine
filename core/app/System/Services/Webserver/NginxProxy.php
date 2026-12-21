<?php

namespace App\System\Services\Webserver;

use App\Integrations\Tunnels\PanelAlphaConnect;
use App\Lib\Domains\HttpsPorts;
use App\Lib\Domains\RedirectTarget;
use App\Lib\Helpers\Config;
use App\Lib\Overlay\OverlayDirectives;
use App\Lib\Overlay\OverlayStore;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\Models\User;
use App\System\Privileged;
use App\System\Project\Domain as ProjectDomain;
use App\System\Project\MaintenanceMode;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;

/**
 * @psalm-import-type HttpRule from \App\System\Services\Webserver\RoutingCompiler
 * @psalm-import-type StreamRule from \App\System\Services\Webserver\RoutingCompiler
 */
class NginxProxy extends AbstractWebserver implements WebserverInterface
{
    /**
     * Ports whose listeners have to match the rendered config for it to be live.
     */
    private const LISTEN_PORTS = [80, 443];

    private const HTTPS_PORT = 443;

    /** Whether this nginx-proxy runs behind an edge server: 80/443 become one loopback listener on 127.0.0.1:8099. */
    private bool $internal = false;

    private const MODSECURITY_MODULE = 'ngx_http_modsecurity_module';

    /**
     * A LISTEN (st 0A) row of /proc/net/tcp: `sl local_address rem_address st ...`.
     */
    private const PROC_NET_TCP_LISTEN_ROW = '/^\s*\d+:\s+([0-9A-F]{8}):([0-9A-F]{4})\s+[0-9A-F]{8}:[0-9A-F]{4}\s+0A\b/';

    public function getDetails(): array
    {
        return [
            'name' => 'Nginx + Apache',
            'version' => $this->version(),
            'slug' => 'nginx-proxy',
            'metadata' => [],
        ];
    }

    /**
     * Runs nginx-proxy behind an edge server instead of on 80/443: its HTTP and HTTPS listeners for Docker projects and
     * the panel move to 127.0.0.1:8099, plain HTTP (the edge terminates TLS), and it trusts the forwarded headers from
     * loopback only. Every other port it binds stays on the host: the panel's Admin Area, projects' extra HTTP ports,
     * and raw TCP/UDP through `stream {}`. Only `Webserver::internalProxyDriver()` places it so.
     */
    public function internal(bool $internal = true): static
    {
        $this->internal = $internal;

        return $this;
    }

    public function isInternal(): bool
    {
        return $this->internal;
    }

    /** The compose service this nginx-proxy runs in: `sites-http` in front, `sites-proxy` behind an edge server. */
    public function serviceName(): string
    {
        return $this->internal ? ProxyServer::INTERNAL_SERVICE : 'sites-http';
    }

    /** The front nginx's, named; the Apache behind it runs in each project's own container. */
    private function version(): ?string
    {
        $nginx = (new WebserverVersion($this->system))->nginx();

        return $nginx === null ? null : 'nginx '.$nginx;
    }

    public function addDomain(Domain $domain): void
    {
        $this->createDomainConfig($domain);
    }

    /**
     * @param  ?array<Domain>  $domains
     */
    public function rebuildConfig(?array $domains = null): void
    {
        $domains ??= Domain::getAll();
        $this->nginxConfig()->batch(function () use ($domains): void {
            $this->rebuildSharedConfig($domains);
            $this->rebuildDomainConfigs($domains);
        });
    }

    /**
     * A domain's vhost is rendered from that domain and its own project only, so the ones left after a project's
     * domains went are as they were: only what spans the domains is rendered again - the main config, the app
     * proxy and the proxy rules - and stray vhosts are pruned. A full {@see rebuildConfig()} writes every domain's
     * vhost again, about four root broker calls each.
     *
     * @param  ?array<Domain>  $domains
     */
    public function rebuildAfterDomainsRemoved(?array $domains = null): void
    {
        $this->rebuildSharedConfig($domains ?? Domain::getAll());
        $this->pruneDomainConfigs();
    }

    /**
     * Everything but the domains' own vhosts.
     *
     * @param  array<Domain>  $domains
     */
    protected function rebuildSharedConfig(array $domains): void
    {
        $this->rebuildMainConfig();
        $this->nginxConfig()->batch(function () use ($domains): void {
            $this->rebuildAppProxyConfig();

            $compiler = new RoutingCompiler($this->system);
            $this->renderCustomProxyRules($this->internalRules($compiler->compile($domains)));
        });
    }

    /** sites-proxy behind an edge server, else sites-http while nginx-proxy is the front. */
    protected function nginxTestService(): ?string
    {
        if ($this->internal) {
            return ProxyServer::INTERNAL_SERVICE;
        }

        return $this->runsAsFront() ? 'sites-http' : null;
    }

    /**
     * Behind an edge server the rules on 80/443 arrive on loopback, plain, with TLS already ended and `Host` kept; a
     * rule on any other port keeps its own host listener.
     *
     * @param  array{http: list<HttpRule>, stream: list<StreamRule>}  $compiledRules
     * @return array{http: list<HttpRule>, stream: list<StreamRule>}
     */
    private function internalRules(array $compiledRules): array
    {
        if (! $this->internal) {
            return $compiledRules;
        }

        $compiledRules['http'] = array_map(function (array $rule): array {
            if (! in_array((int) $rule['listen_port'], self::LISTEN_PORTS, true)) {
                return $rule;
            }

            return [
                ...$rule,
                'listen_ip' => ProxyServer::INTERNAL_HOST,
                'listen_port' => ProxyServer::INTERNAL_PORT,
                'ssl_enabled' => false,
            ];
        }, $compiledRules['http']);

        return $compiledRules;
    }

    /**
     * Render the persisted, non-generated proxy rules. A `*` rule takes IPv6 too
     * where the main config listens on it; an IPv4-only host cannot bind [::].
     *
     * @param  array{http: list<HttpRule>, stream: list<StreamRule>}  $compiledRules
     */
    private function renderCustomProxyRules(array $compiledRules): void
    {
        $ips = $this->getAllIpsVars();
        $listenIpv6 = $ips['ips_v6'] !== [];
        // Behind an edge server the per-address binds moved to loopback, so a `*` rule takes no host address.
        $hostIps = $this->internal ? [] : [...$ips['ips_v4'], ...$ips['ips_v6']];
        $this->renderProxyRuleVhosts($compiledRules['http'], $listenIpv6, $hostIps);
        $this->renderStreamRules($compiledRules['stream'], $listenIpv6);
        $this->syncProxyRulePorts([...$compiledRules['http'], ...$compiledRules['stream'], ...self::httpsPortRules(), ...self::appLitePortRules()]);
    }

    private function rebuildMainConfig(): void
    {
        $confPath = $this->mainConfigPath();
        $confTemplatePath = $this->system->engineDirPath().'/templates/webserver-nginx-proxy.blade.php';
        $confTemplate = $this->system->filesystem()->fileGetContents($confTemplatePath);

        $modseConfig = Setting::getModsecConfig();
        $templateVars = [
            'modsecurity_enabled' => self::modsecurityLoaded(),
            // The Admin Area port's default server is the app-lite vhost's own while that front is on.
            'extra_https_ports' => array_values(array_diff(array_keys(HttpsPorts::held()), self::appLiteAaPorts())),
            'edge_internal' => $this->internal,
            'internal_http_listen' => ProxyServer::INTERNAL_HOST.':'.ProxyServer::INTERNAL_PORT,
            ...$this->getAllIpsVars(),
            ...$this->getFallbackVars(),
            ...$this->getSslCertVars(),
        ];
        $conf = Blade::render($confTemplate, $templateVars);
        $this->system->filesystem()->filePutContents($confPath, $conf);
    }

    /** @param  list<string>  $removedNames  panel names going away, left off the Admin Area's port */
    private function rebuildAppProxyConfig(array $removedNames = []): void
    {
        $appLiteVars = config('env.APP_LITE_PROXY_ENABLED') ? $this->appLiteVars() : null;
        if ($appLiteVars === null) {
            $this->system->runProcess(Privileged::files()->removeIfExists($this->appLiteConfigPath()));

            return;
        }

        $this->renderAppLiteFromLegacyTemplate($appLiteVars, $removedNames);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/nginx-proxy/app-lite'));
    }

    /**
     * The app-lite areas this nginx-proxy serves, or null for none. Behind an edge server the edge holds 80/443 and
     * the panel's catch-all there, so only an area on a port of its own stays here, bound on the host: the Admin Area
     * on :8443, which the main config leaves to this vhost (appLiteAaPorts()) and the edge does not take.
     *
     * @return ?array<string, mixed>
     */
    private function appLiteVars(): ?array
    {
        $vars = $this->getAppProxyVars();
        if ($this->internal) {
            if (! self::isOwnAppLitePort((int) $vars['ca_port'])) {
                $vars['client_area'] = '';
            }
            if (! self::isOwnAppLitePort((int) $vars['aa_port'])) {
                $vars['admin_area'] = '';
            }
            if ($vars['client_area'] === '' && $vars['admin_area'] === '') {
                return null;
            }
        }

        return $vars;
    }

    /**
     * A port an app-lite area listens on by itself: anything but 80 and 443, which belong to the front. No port at
     * all (a Community panel has no Admin Area, so APP_LITE_AA_PORT is empty) is not one.
     */
    private static function isOwnAppLitePort(?int $port): bool
    {
        return $port !== null && $port >= 1 && $port <= 65535 && ! in_array($port, self::LISTEN_PORTS, true);
    }

    /**
     * The app-lite vhost from its template, when that still ships; the persisted
     * system proxy rules the RoutingCompiler renders are meant to replace it.
     *
     * @param  array<string, mixed>  $appLiteVars
     * @param  list<string>  $removedNames
     */
    private function renderAppLiteFromLegacyTemplate(array $appLiteVars, array $removedNames = []): void
    {
        $confTemplatePath = $this->system->engineDirPath().'/templates/virtualHost-nginx-proxy-app-lite.blade.php';
        if (! $this->system->filesystem()->fileExists($confTemplatePath)) {
            return;
        }

        $confTemplate = $this->system->filesystem()->fileGetContents($confTemplatePath);
        $sslCertVars = $this->getSslCertVars();
        $templateVars = [
            ...$appLiteVars,
            ...$this->getAllIpsVars(),
            ...$sslCertVars,
            'aa_servers' => [
                [
                    'server_name' => (string) $appLiteVars['aa_server_name'],
                    'cert' => $sslCertVars['ssl_cert_file'],
                    'key' => $sslCertVars['ssl_cert_key_file'],
                    'default' => true,
                ],
                ...$this->adminAreaNamedServers($appLiteVars, $removedNames),
            ],
        ];
        $virtualHost = Blade::render($confTemplate, $templateVars);
        $this->nginxConfig()->write($this->appLiteConfigPath(), $virtualHost);
    }

    /**
     * The panel's own names on the Admin Area's port, each with the certificate its domain has on 443. The default
     * server there carries the engine's certificate, made for the server's address, so a browser opening the Admin
     * Area on the panel's name (https://<name>:8443, where the Hub sends it back) would get a certificate for another
     * name. Only on a port of its own: on 80/443 the panel's domains have their own vhosts.
     *
     * @param  array<string, mixed>  $appLiteVars
     * @param  list<string>  $removedNames
     * @return list<array{server_name: string, cert: string, key: string, default: false}>
     */
    private function adminAreaNamedServers(array $appLiteVars, array $removedNames): array
    {
        if (($appLiteVars['admin_area'] ?? '') === '' || ! self::isOwnAppLitePort((int) ($appLiteVars['aa_port'] ?? 0))) {
            return [];
        }
        $panel = User::findByUsername((string) ($appLiteVars['aa_proxy_host'] ?? ''));
        if ($panel === null) {
            return [];
        }

        $servers = [];
        foreach ($panel->getDomains() as $domain) {
            $name = (string) $domain->domain;
            if ($name === (string) $appLiteVars['aa_server_name'] || in_array($name, $removedNames, true)) {
                continue;
            }
            $ssl = $this->sslTemplateVars($this->system->project($panel)->domain($domain));
            if ($ssl === []) {
                continue;
            }
            $servers[] = ['server_name' => $name, 'cert' => $ssl['ssl_cert_pem_file'], 'key' => $ssl['ssl_cert_key_file'], 'default' => false];
        }

        return $servers;
    }

    private function appLiteConfigPath(): string
    {
        return $this->system->engineDirPath().'/webserver-config/nginx-proxy/vhosts/app-lite.conf';
    }

    /**
     * True when main nginx.conf still uses wildcard default listens: address-specific vhost listens then need a full
     * container restart, as a reload fails with EADDRINUSE on the old wildcard sockets; IP-bound, a reload is enough.
     */
    public function needsIpListenerRebind(): bool
    {
        if ($this->internal) {
            return false;
        }
        $confPath = $this->mainConfigPath();
        try {
            $contents = $this->system->filesystem()->fileGetContents($confPath);
        } catch (\Throwable $e) {
            return true;
        }

        return (bool) preg_match('/^\s*listen\s+80(\s+default_server)?\s*;/m', $contents)
            || (bool) preg_match('/^\s*listen\s+443\s+ssl(\s+default_server)?\s*;/m', $contents);
    }

    /**
     * A rebind restarts the container from the host: `/etc/init.d/nginx restart`
     * inside it exits PID 1 and loops the webserver (see Modsec::restartWebserver).
     */
    public function reload(bool $rebindIpListeners = false): void
    {
        if ($this->internal) {
            // One loopback listener, so a change never moves a socket: a reload is all it needs, and a config it
            // refuses leaves the running one in place.
            $this->reloadInternal();
            $this->ensureReloadApplied(restartIfNeeded: false);

            return;
        }
        if ($rebindIpListeners) {
            $this->system->webserver()->restartWebserverContainerFromHost();

            return;
        }
        $this->reloadNginx();
        $this->ensureReloadApplied();
    }

    /**
     * nginx as the internal proxy behind an edge server (`sites-proxy`), which is never the front. Tested and reloaded
     * holding the vhost lock, as {@see reloadNginx()} is.
     */
    private function reloadInternal(): void
    {
        VhostLock::run(function (): void {
            $this->system->webserver()->assertNginxConfigAccepted(ProxyServer::INTERNAL_SERVICE);
            $this->system->exec(Privileged::engineServices($this->system->composeFilePath())->proxyNginxReload());
        });
    }

    /**
     * Reload for a vhost-only change, which never moves a listener: never restarts the
     * container, since a restart closes :80/:443 for the whole host; a reload that did not take is logged.
     */
    public function reloadRouting(): void
    {
        if ($this->internal) {
            $this->reloadInternal();

            return;
        }
        $this->reloadNginx();
        $this->ensureReloadApplied(restartIfNeeded: false);
    }

    /**
     * Restart when the reload did not take: it exits 0 even when the master cannot bind its new listeners and keeps
     * the old config; only the listeners tell. A routing-only reload cannot move a listener: it passes false, and logs.
     */
    private function ensureReloadApplied(bool $restartIfNeeded = true): void
    {
        if ($this->listenersSettle()) {
            return;
        }

        if (! $restartIfNeeded) {
            Log::warning(
                'nginx-proxy routing reload did not apply: the running listeners do not match '
                .'the rendered config. Not restarting the webserver, because a routing change '
                .'does not alter the listen addresses; the container restart would drop live '
                .'connections without addressing the mismatch.'
            );

            return;
        }

        $this->restartAfterFailedReload();
    }

    private function restartAfterFailedReload(): void
    {
        Log::warning(
            'nginx-proxy reload did not apply: the running listeners do not match '
            .'the rendered config, so the webserver is still serving the '
            .'configuration it booted with. Restarting the container.'
        );
        try {
            $this->system->webserver()->restartWebserverContainerFromHost();
        } catch (\Throwable $e) {
            Log::error('nginx-proxy restart after a failed reload did not run: '.$e->getMessage());

            return;
        }

        if (! $this->listenersSettle()) {
            Log::error(
                'nginx-proxy still does not listen where the rendered config says after a restart; '
                .'sites added since it started are not being served.'
            );
        }
    }

    /**
     * nginx retries a failed bind five times at 500ms, so recheck a few times first.
     */
    private function listenersSettle(): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt > 0) {
                $this->pauseBeforeRecheck();
            }
            if ($this->listenersMatchConfig()) {
                return true;
            }
        }

        return false;
    }

    protected function pauseBeforeRecheck(): void
    {
        sleep(2);
    }

    /**
     * Whether every IPv4 address the main config declares (every vhost derives from it) is bound; a check that cannot
     * run reads as matching. Extra listeners are fine: with `network_mode: host` /proc/net/tcp is the whole host's.
     */
    public function listenersMatchConfig(): bool
    {
        if ($this->internal) {
            // Its only listener is loopback:8099, which no vhost or rule moves; every host port it keeps belongs to
            // another server's config, so comparing them here would compare the edge's sockets.
            return true;
        }
        try {
            $configured = $this->configuredListenAddresses();
            $bound = $this->boundListenAddresses();
        } catch (\Throwable $e) {
            Log::warning('nginx-proxy listener check skipped: '.$e->getMessage());

            return true;
        }

        foreach (self::LISTEN_PORTS as $port) {
            if (empty($configured[$port])) {
                continue;
            }
            if (array_diff($configured[$port], $bound[$port] ?? []) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * IPv4 listen addresses the rendered main config declares, by port; a bare
     * `listen 80` is the wildcard. Bracketed IPv6 lines never match, deliberately.
     *
     * @return array<int, list<string>>
     */
    private function configuredListenAddresses(): array
    {
        $conf = $this->system->filesystem()->fileGetContents($this->mainConfigPath());

        $found = [];
        preg_match_all('/^\s*listen\s+([0-9.]+:)?(\d+)\b/m', $conf, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $port = (int) $match[2];
            if (! in_array($port, self::LISTEN_PORTS, true)) {
                continue;
            }
            $found[$port][] = $match[1] === '' ? '0.0.0.0' : rtrim($match[1], ':');
        }

        return self::sortedUniqueByPort($found);
    }

    /**
     * IPv4 addresses nginx is actually listening on, by port. Read from /proc/net/tcp rather than `ss` or `netstat`,
     * neither of which the webserver image ships.
     *
     * @return array<int, list<string>>
     */
    private function boundListenAddresses(): array
    {
        $raw = $this->system->exec(
            Privileged::engineServices($this->system->composeFilePath())->openTcpSockets()
        );

        $bound = [];
        foreach (explode("\n", $raw) as $line) {
            if (! preg_match(self::PROC_NET_TCP_LISTEN_ROW, $line, $match)) {
                continue;
            }
            $port = (int) hexdec($match[2]);
            if (! in_array($port, self::LISTEN_PORTS, true)) {
                continue;
            }
            $bound[$port][] = self::hexToIpv4($match[1]);
        }

        return self::sortedUniqueByPort($bound);
    }

    /**
     * @param  array<int, list<string>>  $addressesByPort
     * @return array<int, list<string>>
     */
    private static function sortedUniqueByPort(array $addressesByPort): array
    {
        return array_map(static function (array $addresses): array {
            $addresses = array_values(array_unique($addresses));
            sort($addresses);

            return $addresses;
        }, $addressesByPort);
    }

    /** /proc/net/tcp stores the local address as little-endian hex. */
    private static function hexToIpv4(string $hex): string
    {
        $bytes = array_map('hexdec', str_split($hex, 2));

        return implode('.', array_reverse($bytes));
    }

    private function mainConfigPath(): string
    {
        return $this->system->engineDirPath().'/webserver-config/nginx-proxy/nginx.conf';
    }

    public function restart(): void
    {
        $this->system->webserver()->restartWebserverContainerFromHost($this->serviceName());
    }

    public function listDomains(): array
    {
        $dir = $this->domainsConfigsDirPath();
        $domains = [];
        foreach ((new \FilesystemIterator($dir)) as $file) {
            if (! ($file instanceof \SplFileInfo)) {
                continue;
            }
            if ($file->getExtension() == 'conf') {
                $domains[] = substr($file->getFilename(), 0, -5);
            }
        }

        return $domains;
    }

    /**
     * The nginx-proxy vhost directory, whatever webserver is current.
     */
    public function domainsConfigsDirPath(): string
    {
        return $this->system->engineDirPath().'/webserver-config/nginx-proxy/vhosts';
    }

    public function domainConfigExists(string $domainName): bool
    {
        return file_exists($this->domainsConfigsDirPath().'/'.$domainName.'.conf');
    }

    public function createDomainConfig(Domain $domain): void
    {
        $domainName = $domain->domain;
        $user = $domain->getUser();
        $isDind = $user->getTemplate() === 'dind';

        // Behind an edge server this nginx-proxy only routes Docker projects and the panel: a PHP site is the edge's
        // own, and a vhost for it here would listen on a loopback port the edge does not forward it to.
        if ($this->internal && ! $isDind) {
            $this->deleteDomainConfig($domainName);

            return;
        }

        $domainVars = $this->domainTemplateVars($domain, $user);
        $templateVars = array_merge(
            $domainVars,
            SitePasswordProtection::nginxTemplateVars($user),
            SiteIpAccess::nginxTemplateVars($user),
            OverlayDirectives::templateVars((new OverlayStore)->effective($user)),
            CookieIsolation::forDomain($domain, $user, $domainVars['trusted_fronts'] !== []),
            $this->httpAcmeChallengeTemplateVars($domain),
            $this->sslTemplateVars($this->system->project($user)->domain($domain)),
        );

        if ($isDind) {
            $templateVars = array_merge($templateVars, $this->dindProxyTemplateVars($user, $domainName));
        }
        $templateVars['php_server_upstream'] = $this->phpServerUpstream($user, $isDind);
        $templateVars = array_merge($templateVars, $this->internalTemplateVars($templateVars));

        $domainLogsDir = "{$this->logsDirPath()}/{$domainName}";
        $this->system->exec(Privileged::files()->makeDirectories($domainLogsDir));

        // Staged and renamed over the old file, never rewritten in place: two renders of one domain at once (parallel
        // project operations) each truncated and wrote the same file, the shorter vhost kept the tail of the longer
        // one, and that fails `nginx -t` for the whole server, so every later reload failed too. Left in place only
        // when nginx accepts it.
        $domainConfigFile = "{$this->domainsConfigsDirPath()}/{$domainName}.conf";
        $this->nginxConfig()->write(
            $domainConfigFile,
            Blade::render((string) file_get_contents($this->domainTemplatePath($isDind)), $templateVars),
        );

        // A name of the panel's is served on the Admin Area's port too, with this certificate.
        if (config('env.APP_LITE_PROXY_ENABLED') && $user->username === Config::getStringValue('env.APP_LITE_PROXY_AA_HOST')) {
            $this->rebuildAppProxyConfig();
        }
    }

    /**
     * The variables behind an edge server: one plain listener on loopback, the visitor's scheme and address taken from
     * the edge's forwarded headers, and no certificate of its own (the edge terminates TLS with the same certificate).
     *
     * @param  array<string, mixed>  $templateVars
     * @return array<string, mixed>
     */
    private function internalTemplateVars(array $templateVars): array
    {
        if (! $this->internal) {
            return [];
        }

        $vars = [
            'edge_internal' => true,
            'internal_http_listen' => ProxyServer::internalUpstream(),
            'ssl_enabled' => false,
        ];

        // A Docker project usually has a rule on 443, but one that only publishes 80 must still answer over the
        // edge's HTTPS: the internal proxy routes the visitor to the same project either way.
        if (($templateVars['proxy_https'] ?? null) === null && ($templateVars['proxy_http'] ?? null) !== null) {
            $vars['proxy_https'] = $templateVars['proxy_http'];
        }

        return $vars;
    }

    /**
     * @return array<string, mixed>
     */
    private function domainTemplateVars(Domain $domain, User $user): array
    {
        $ips = self::siteListenIps($user);

        return [
            'user' => $user->username,
            'suspended' => $user->isSuspendedAsStored(),
            'ips_v4' => $ips['ipv4'],
            'ips_v6' => $ips['ipv6'],
            'domain' => $domain->domain,
            'aliases' => $domain->getVhostAltNames(),
            'redirect_url' => $this->safeRedirectUrl($domain->getRedirectUrl()),
            'force_https_redirect' => $domain->forceHttpsRedirectEnabled(),
            'relative_document_root' => $domain->getDocumentRoot(),
            'app_port' => $user->getAppPort() ?? 80,
            'app_ssl_port' => $user->getAppPort() ?? 443,
            'https_ports' => HttpsPorts::of($domain),
            'https_redirect_port' => HttpsPorts::main($domain),
            'maintenance' => MaintenanceMode::templateVars($user, $domain->domain),
            'trusted_fronts' => PanelAlphaConnect::trustedFrontsFor($domain),
        ];
    }

    /**
     * The addresses a project's sites answer on over 80 and 443: its own and, once it has dedicated ones, still the
     * engine's default address, where its DNS may still point; a name-based site on one more address takes nothing from
     * another project. Other ports keep the project's own addresses, where they may be exclusive.
     *
     * @return array{ipv4: list<string>, ipv6: list<string>}
     */
    private static function siteListenIps(User $user): array
    {
        $own = $user->getBindIpAddresses();
        $default = User::defaultBindIpAddresses();

        return [
            'ipv4' => array_values(array_unique([...$own['ipv4'], ...$default['ipv4']])),
            'ipv6' => array_values(array_unique([...$own['ipv6'], ...$default['ipv6']])),
        ];
    }

    /**
     * Where a PHP hosting site goes while a shared PHP server runs behind this front (127.0.0.1:8098, plain HTTP,
     * TLS ended here); null sends it to Apache in its account container. Docker and git projects always go
     * to their own container.
     */
    private function phpServerUpstream(User $user, bool $isDind): ?string
    {
        if ($isDind || ! PhpServer::servesUser($user)) {
            return null;
        }

        return PhpServer::isShared($this->phpServer()) ? PhpServer::upstream() : null;
    }

    /**
     * The PHP server behind this front, resolved as the facade resolves it. The host-state file is a symlink, which
     * the broker's file actions refuse.
     */
    private function phpServer(): string
    {
        return PhpServer::fromEngineDir($this->system->engineDirPath());
    }

    private function domainTemplatePath(bool $isDind): string
    {
        $templatesDir = $this->system->templatesDirPath();

        return $isDind
            ? "{$templatesDir}/dind/virtualHost-nginx-proxy.blade.php"
            : "{$templatesDir}/virtualHost-nginx-proxy.blade.php";
    }

    /**
     * Drops a stored redirect URL holding nginx metacharacters (rows older than
     * `App\Rules\RedirectUrl`): one such URL fails the reload for every site on the host.
     */
    private function safeRedirectUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        if (preg_match("/[\s\"'\\$;{}`]/", $url) === 1) {
            Log::warning(
                'Refusing to render a redirect URL with nginx metacharacters for domain; '
                .'clear or re-enter it in the panel.'
            );

            return null;
        }

        return RedirectTarget::ascii($url);
    }

    /**
     * The TLS block's vars, only once its cert and key exist (self-signed if need
     * be): one vhost naming a missing file breaks every reload on the host.
     *
     * @return array<string, mixed>
     */
    public function sslTemplateVars(ProjectDomain $connection): array
    {
        $domain = $connection->model();
        if (! $domain->sslEnabled() || ! $connection->ensureServableCertificate()) {
            return [];
        }

        $certDir = "{$connection->project()->projectDirPath()}/ssl-certs";

        return [
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => "{$certDir}/{$domain->domain}.pem",
            'ssl_cert_key_file' => "{$certDir}/{$domain->domain}.key",
        ];
    }

    /**
     * Build proxy_http / proxy_https / proxy_extra for the DinD vhost template, only from this domain's ProxyRule rows
     * (no app_port fallback), each with ips_v4/ips_v6 resolved from ProxyRule.listen_ip (* = all account IPs).
     *
     * @return array{
     *   proxy_http: ?array{host: string, port: int, protocol: string, ips_v4: list<string>, ips_v6: list<string>},
     *   proxy_https: ?array{host: string, port: int, protocol: string, ips_v4: list<string>, ips_v6: list<string>},
     *   proxy_extra: list<array{listen_port: int, host: string, port: int, protocol: string, ips_v4: list<string>, ips_v6: list<string>}>
     * }
     */
    private function dindProxyTemplateVars(User $user, string $domainName): array
    {
        $accountIps = $user->getBindIpAddresses();
        $siteIps = self::siteListenIps($user);
        $rules = $this->httpRulesNamedAfter($domainName);

        $vars = [
            'proxy_http' => null,
            'proxy_https' => null,
            'proxy_extra' => [],
        ];
        foreach ($rules as $rule) {
            if (ProxyRuleUpstream::serves($rule) && ProxyRuleServerName::answersFor($rule, $user->username)) {
                $port = (int) $rule->listen_port;
                $vars = self::withDindUpstream($vars, $port, $this->dindRuleUpstream($rule, in_array($port, [80, 443], true) ? $siteIps : $accountIps));
            }
        }

        return $vars;
    }

    /**
     * Port 80 and 443 each take one upstream, the last rule winning; any other port is an extra.
     *
     * @param  array{proxy_http: ?array, proxy_https: ?array, proxy_extra: list<array>}  $vars
     * @param  array<string, mixed>  $upstream
     * @return array{proxy_http: ?array, proxy_https: ?array, proxy_extra: list<array>}
     */
    private static function withDindUpstream(array $vars, int $listenPort, array $upstream): array
    {
        if ($listenPort === 80) {
            $vars['proxy_http'] = $upstream;
        } elseif ($listenPort === 443) {
            $vars['proxy_https'] = $upstream;
        } else {
            $vars['proxy_extra'][] = array_merge([
                'listen_port' => $listenPort,
            ], $upstream);
        }

        return $vars;
    }

    /**
     * Every enabled HTTP rule whose server_name is this domain, system-scoped CLI rules
     * without a username included; another project's rule is filtered out by the caller.
     *
     * @return iterable<ProxyRule>
     */
    private function httpRulesNamedAfter(string $domainName): iterable
    {
        return ProxyRule::query()
            ->where('transport', 'http')
            ->where('enabled', true)
            ->where('server_name', $domainName)
            ->get();
    }

    /**
     * @param  array{ipv4: list<string>, ipv6: list<string>}  $accountIps
     * @return array{host: string, port: int, protocol: string, ips_v4: list<string>, ips_v6: list<string>}
     */
    private function dindRuleUpstream(ProxyRule $rule, array $accountIps): array
    {
        $listenIps = $this->resolveProxyRuleListenIps($rule->listen_ip, $accountIps);

        return [
            'host' => $rule->upstream_host,
            'port' => (int) $rule->upstream_port,
            'protocol' => $rule->upstream_protocol ?: 'http',
            'ips_v4' => $listenIps['ipv4'],
            'ips_v6' => $listenIps['ipv6'],
        ];
    }

    /**
     * Map ProxyRule.listen_ip onto listen addresses: "*" / null / empty → all account bind IPs; a specific IP → only
     * that address (IPv4 or IPv6), even if it is not currently in the account bind list.
     *
     * @param  array{ipv4: list<string>, ipv6: list<string>}  $accountIps
     * @return array{ipv4: list<string>, ipv6: list<string>}
     */
    private function resolveProxyRuleListenIps(?string $listenIp, array $accountIps): array
    {
        $listenIp = $listenIp !== null ? trim($listenIp) : '';
        if ($listenIp === '' || $listenIp === '*') {
            return [
                'ipv4' => array_values($accountIps['ipv4'] ?? []),
                'ipv6' => array_values($accountIps['ipv6'] ?? []),
            ];
        }

        if (filter_var($listenIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return ['ipv4' => [], 'ipv6' => [$listenIp]];
        }

        return ['ipv4' => [$listenIp], 'ipv6' => []];
    }

    public function rebuildDomainConfig(Domain $domain): void
    {
        $this->createDomainConfig($domain);
    }

    public function deleteDomainConfig(string $domainName): void
    {
        $configFile = $this->domainsConfigsDirPath().'/'.$domainName.'.conf';
        $this->system->exec(Privileged::files()->removeIfExists($configFile));

        // The Admin Area's port must not keep naming the certificate of a name that is going away: one missing
        // certificate file fails every reload on the host.
        if (config('env.APP_LITE_PROXY_ENABLED') && $this->appLiteServesName($domainName)) {
            $this->rebuildAppProxyConfig([$domainName]);
        }
    }

    private function appLiteServesName(string $domainName): bool
    {
        $fs = $this->system->filesystem();
        $path = $this->appLiteConfigPath();

        return $fs->fileExists($path) && str_contains($fs->fileGetContents($path), "server_name {$domainName};");
    }

    public function deleteDomainsConfigs(array $domainNames): void
    {
        foreach ($domainNames as $domainName) {
            $this->deleteDomainConfig($domainName);
        }
    }

    /**
     * A reload rereads the rule files, so a mode or rule set change keeps every site up. Only turning ModSecurity on
     * or off, which loads or drops its module, restarts the container.
     */
    public function toggleModsecurity(): void
    {
        $loadedBefore = $this->mainConfigLoadsModsecurity();
        $this->rebuildMainConfig();
        if ($loadedBefore !== null && $loadedBefore === self::modsecurityLoaded()) {
            $this->reloadRouting();

            return;
        }
        $this->restartForModsecurity();
    }

    private static function modsecurityLoaded(): bool
    {
        return Setting::getModsecConfig()['mode'] !== 'off';
    }

    /** null when the main config cannot be read, so whether the module changes is unknown. */
    private function mainConfigLoadsModsecurity(): ?bool
    {
        try {
            return str_contains($this->system->filesystem()->fileGetContents($this->mainConfigPath()), self::MODSECURITY_MODULE);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Writes the proxy rules' own vhosts again only when they come out different; a vhost on 443 carries
     * its certificate's fingerprint, so a renewal shows too. Domain rules never stand alone, so none are compiled.
     *
     * @return bool whether a vhost changed, so nginx has to reload
     */
    public function refreshProxyRuleCertificates(): bool
    {
        $ips = $this->getAllIpsVars();
        $rules = (new RoutingCompiler($this->system))->compile([])['http'];
        $vhosts = $this->proxyRuleVhosts($rules, $ips['ips_v6'] !== [], [...$ips['ips_v4'], ...$ips['ips_v6']]);
        if ($vhosts === $this->renderedProxyRuleVhosts()) {
            return false;
        }
        $this->writeProxyRuleVhosts($vhosts);

        return true;
    }

    /**
     * Render persisted HTTP proxy rules to vhost config files, one per port and server name.
     *
     * @param  array<array>  $httpRules  HTTP rules from RoutingCompiler
     *
     * @psalm-param list<HttpRule> $httpRules
     */
    protected function renderProxyRuleVhosts(array $httpRules, bool $listenIpv6, array $hostIps = []): void
    {
        $this->writeProxyRuleVhosts($this->proxyRuleVhosts($httpRules, $listenIpv6, $hostIps));
    }

    /**
     * One vhost per port and server name. On 443 a rule takes the server's trusted certificate that
     * covers its name, when there is one.
     *
     * @psalm-param list<HttpRule> $httpRules
     *
     * @return array<string, string> config path => contents, by path
     */
    private function proxyRuleVhosts(array $httpRules, bool $listenIpv6, array $hostIps): array
    {
        $vhostsDir = $this->domainsConfigsDirPath();
        $certificates = app(ProxyRuleCertificate::class, ['system' => $this->system]);
        $vhosts = [];
        foreach ($this->groupStandaloneProxyRules($httpRules) as $identifier => $ruleGroup) {
            $ruleGroup = self::withTrustedCertificate($certificates, $ruleGroup);
            $ruleGroup['edge_internal'] = $this->internal;
            $vhosts["{$vhostsDir}/proxy_rule-{$identifier}.conf"] = self::renderHttpProxyRule(self::proxyRuleTemplateVars($ruleGroup), $listenIpv6, $hostIps);
        }
        ksort($vhosts);

        return $vhosts;
    }

    /** @return array<string, string> config path => contents, by path */
    private function renderedProxyRuleVhosts(): array
    {
        $vhosts = [];
        foreach ($this->proxyRuleConfigPaths() as $configPath) {
            $vhosts[$configPath] = (string) $this->system->filesystem()->cat($configPath);
        }
        ksort($vhosts);

        return $vhosts;
    }

    /** @return list<string> Engine proxy-rule vhosts: the current `proxy_rule-` files and legacy `proxy-rule-<port>_` ones. */
    private function proxyRuleConfigPaths(): array
    {
        $dir = $this->domainsConfigsDirPath();

        return [
            ...(glob($dir.'/proxy_rule-*.conf') ?: []),
            ...(glob($dir.'/proxy-rule-[0-9]*_*.conf') ?: []),
        ];
    }

    /** @param  array<string, string>  $vhosts  config path => contents */
    private function writeProxyRuleVhosts(array $vhosts): void
    {
        $vhostsDir = $this->domainsConfigsDirPath();
        $previous = $this->renderedProxyRuleVhosts();
        $this->system->exec(Privileged::files()->makeDirectories($vhostsDir));
        $this->system->exec(Privileged::fileLines()->removeProxyRuleConfigsIfAny($vhostsDir));
        $this->nginxConfig()->batch(function () use ($vhosts, $previous): void {
            foreach ($vhosts as $configPath => $vhostConfig) {
                // A rule's file nginx refuses goes back to what it was before the clear above, not to nothing.
                $this->nginxConfig()->replace($configPath, $vhostConfig, $previous[$configPath] ?? null);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $ruleGroup
     * @return array<string, mixed>
     */
    private static function withTrustedCertificate(ProxyRuleCertificate $certificates, array $ruleGroup): array
    {
        if ((int) $ruleGroup['listen_port'] !== self::HTTPS_PORT) {
            return $ruleGroup;
        }
        $files = $certificates->covering($ruleGroup['server_names']);

        return $files === null ? $ruleGroup : array_merge($ruleGroup, [
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => $files['pem'],
            'ssl_cert_key_file' => $files['key'],
            'ssl_cert_sha256' => $files['sha256'],
        ]);
    }

    /**
     * The rules that need their own vhost, grouped by port and server name.
     *
     * @psalm-param list<HttpRule> $httpRules
     *
     * @return array<string, array<string, mixed>>
     */
    private function groupStandaloneProxyRules(array $httpRules): array
    {
        $domainOwnedNames = array_keys(ProxyRuleServerName::owners());

        $rulesByIdentifier = [];
        foreach ($httpRules as $rule) {
            if (! self::isStandaloneProxyRule($rule, $domainOwnedNames)) {
                continue;
            }
            $identifier = self::proxyRuleIdentifier($rule);
            if (! isset($rulesByIdentifier[$identifier])) {
                $rulesByIdentifier[$identifier] = self::proxyRuleGroup($rule);
            } elseif (! empty($rule['server_name']) && ! in_array($rule['server_name'], $rulesByIdentifier[$identifier]['server_names'])) {
                $rulesByIdentifier[$identifier]['server_names'][] = $rule['server_name'];
            }
        }

        return $rulesByIdentifier;
    }

    /**
     * A rule named exactly after a domain or alias is rendered into that domain's vhost
     * by the DinD template, and a generated one never stands alone; wildcards do.
     *
     * @param  list<string>  $domainOwnedNames
     */
    private static function isStandaloneProxyRule(array $rule, array $domainOwnedNames): bool
    {
        $serverName = (string) ($rule['server_name'] ?? '');
        $ownedByDomain = $serverName !== '' && $serverName !== '_'
            && in_array(strtolower($serverName), $domainOwnedNames, true);

        return ! $ownedByDomain && ($rule['is_generated'] ?? false) !== true;
    }

    private static function proxyRuleIdentifier(array $rule): string
    {
        $identifier = $rule['listen_port'].'_'.($rule['server_name'] ?? 'wildcard');

        return preg_replace('/[^a-z0-9_-]/', '_', strtolower((string) $identifier));
    }

    /**
     * @return array<string, mixed>
     */
    private static function proxyRuleGroup(array $rule): array
    {
        return [
            'id' => $rule['id'],
            'listen_port' => $rule['listen_port'],
            'listen_ip' => $rule['listen_ip'],
            'server_names' => [($rule['server_name'] ?? '') ?: '_'],
            'upstream_host' => $rule['upstream_host'],
            'upstream_port' => $rule['upstream_port'],
            'upstream_protocol' => $rule['upstream_protocol'],
            'ssl_enabled' => $rule['ssl_enabled'] ?? false,
            'ssl_cert_pem_file' => $rule['ssl_cert_pem_file'] ?? null,
            'ssl_cert_key_file' => $rule['ssl_cert_key_file'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $ruleGroup
     * @return array<string, mixed>
     */
    private static function proxyRuleTemplateVars(array $ruleGroup): array
    {
        $templateVars = [
            'id' => $ruleGroup['id'],
            'listen_ip' => $ruleGroup['listen_ip'],
            'listen_port' => $ruleGroup['listen_port'],
            'server_names' => $ruleGroup['server_names'],
            'upstream_protocol' => $ruleGroup['upstream_protocol'],
            'upstream_host' => $ruleGroup['upstream_host'],
            'upstream_port' => $ruleGroup['upstream_port'],
            'ssl_enabled' => $ruleGroup['ssl_enabled'],
            'edge_internal' => $ruleGroup['edge_internal'] ?? false,
        ];

        if ($ruleGroup['ssl_enabled']) {
            $templateVars['ssl_cert_pem_file'] = $ruleGroup['ssl_cert_pem_file'];
            $templateVars['ssl_cert_key_file'] = $ruleGroup['ssl_cert_key_file'];
            $templateVars['ssl_cert_sha256'] = $ruleGroup['ssl_cert_sha256'] ?? null;
        }

        return $templateVars;
    }

    /**
     * Generate nginx HTTP vhost config for a proxy rule. Log names keep the bare
     * address; only `listen` needs IPv6 brackets.
     *
     * @param array{
     *   id: int,
     *   listen_ip: string,
     *   listen_port: int,
     *   server_names: array<string>,
     *   upstream_protocol: string,
     *   upstream_host: string,
     *   upstream_port: int,
     *   ssl_enabled: bool,
     *   ssl_cert_pem_file?: ?string,
     *   ssl_cert_key_file?: ?string,
     *   ssl_cert_sha256?: ?string,
     *   edge_internal?: bool
     * } $vars
     */
    public static function renderHttpProxyRule(array $vars, bool $listenIpv6 = false, array $hostIps = []): string
    {
        $serverNames = implode(' ', $vars['server_names']);
        $ip = $vars['listen_ip'];
        $logAddress = $ip === '*' ? (string) $vars['listen_port'] : "{$ip}:{$vars['listen_port']}";
        $sslConfig = self::proxyRuleSslDirectives($vars);

        $upstreamProtocol = $vars['upstream_protocol'] ?? 'http';
        $scheme = $upstreamProtocol === 'https' ? 'https' : 'http';

        $listen = self::proxyRuleListen($vars, $listenIpv6, $hostIps);
        // Behind an edge server TLS ended at the edge: the rule is reached over plain loopback and the visitor's
        // scheme is the one the edge wrote.
        $visitorScheme = ! empty($vars['edge_internal']) ? '$http_x_forwarded_proto' : '$scheme';

        return self::httpProxyRuleConfig($vars, $listen, $serverNames, $logAddress, $sslConfig, $scheme, $visitorScheme);
    }

    private static function httpProxyRuleConfig(
        array $vars,
        string $listen,
        string $serverNames,
        string $logAddress,
        string $sslConfig,
        string $scheme,
        string $visitorScheme,
    ): string {
        return <<<NGINX
upstream upstream-{$vars['id']}-{$vars['upstream_host']}-{$vars['upstream_port']} {
  resolver 127.0.0.54 valid=30s;
  zone upstreams 64k;
  server {$vars['upstream_host']}:{$vars['upstream_port']} resolve;
}
server {
    {$listen}
    server_name {$serverNames};

    access_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/proxy-rule-{$logAddress}.access.log;
    error_log /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy/proxy-rule-{$logAddress}.error.log;
{$sslConfig}

    location / {
        proxy_pass {$scheme}://upstream-{$vars['id']}-{$vars['upstream_host']}-{$vars['upstream_port']};
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto {$visitorScheme};
        proxy_set_header X-Forwarded-Host \$server_name;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_pass_header X-Accel-Buffering;
    }
}
NGINX;
    }

    private static function proxyRuleSslDirectives(array $vars): string
    {
        if (
            ! $vars['ssl_enabled']
            || empty($vars['ssl_cert_pem_file'])
            || empty($vars['ssl_cert_key_file'])
        ) {
            return '';
        }

        $fingerprint = empty($vars['ssl_cert_sha256']) ? '' : "    # certificate sha256 {$vars['ssl_cert_sha256']}\n";

        return $fingerprint.<<<NGINX
    ssl_certificate {$vars['ssl_cert_pem_file']};
    ssl_certificate_key {$vars['ssl_cert_key_file']};
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;
NGINX;
    }

    /**
     * On 80/443 a `*` rule takes the main config's per-address binds instead: a
     * wildcard socket beside them fails every reload with EADDRINUSE.
     */
    private static function proxyRuleListen(array $vars, bool $listenIpv6, array $hostIps): string
    {
        $ssl = $vars['ssl_enabled'] ? ' ssl' : '';
        if ($vars['listen_ip'] === '*' && $hostIps !== [] && in_array((int) $vars['listen_port'], self::LISTEN_PORTS, true)) {
            return implode("\n    ", array_map(
                static fn (string $a): string => 'listen '.(str_contains($a, ':') ? "[{$a}]" : $a).":{$vars['listen_port']}{$ssl};",
                array_values(array_unique($hostIps)),
            ));
        }

        return self::listenDirectives($vars['listen_ip'], $vars['listen_port'], $ssl, $listenIpv6);
    }

    /**
     * `listen` for one address, plus `[::]` for a `*` rule on an IPv6 host: nginx binds
     * [::] ipv6only by default, so it does not clash with the IPv4 wildcard.
     */
    private static function listenDirectives(string $ip, int|string $port, string $parameters, bool $listenIpv6): string
    {
        $listen = 'listen '.self::listenAddress($ip, $port)."{$parameters};";
        if ($ip === '*' && $listenIpv6) {
            $listen .= "\n    listen [::]:{$port}{$parameters};";
        }

        return $listen;
    }

    private static function listenAddress(string $ip, int|string $port): string
    {
        return match (true) {
            $ip === '*' => (string) $port,
            str_contains($ip, ':') => "[{$ip}]:{$port}",
            default => "{$ip}:{$port}",
        };
    }

    /**
     * Render stream rules to stream.conf, always: an empty file clears old rules.
     *
     * @psalm-param list<StreamRule> $streamRules
     */
    private function renderStreamRules(array $streamRules, bool $listenIpv6): void
    {
        $streamConfPath = $this->system->engineDirPath().'/webserver-config/nginx-proxy/stream.conf';
        $this->system->filesystem()->filePutContents($streamConfPath, self::streamConfig($streamRules, $listenIpv6));
    }

    /**
     * Keep the host firewall open for the ports the custom rules listen on. Only a host that has or had such a port
     * touches the firewall: the marker lists the ports the last successful sync was asked to open.
     *
     * @psalm-param list<HttpRule|StreamRule> $rules
     */
    public function syncProxyRulePorts(array $rules): void
    {
        $markerPath = $this->system->engineDirPath().'/webserver-config/nginx-proxy/proxy-rule-ports';
        $wanted = array_keys(ProxyRulePorts::allows($rules));
        sort($wanted);
        // Read quietly: a host that never had such a port has no marker, and a copy of a missing file printed
        // `cp: cannot stat` into every webserver switch.
        $previous = trim($this->system->filesystem()->cat($markerPath) ?? '');
        if ($wanted === [] && $previous === '') {
            return;
        }

        if ($this->proxyRulePorts()->sync($rules)) {
            $this->system->filesystem()->filePutContents($markerPath, implode("\n", $wanted)."\n");
        }
    }

    /**
     * The default servers and firewall allows of the ports domains answer HTTPS on besides 443, after one changed.
     */
    public function applyHttpsPorts(): void
    {
        $this->rebuildMainConfig();
        $compiled = (new RoutingCompiler($this->system))->compile([]);
        $this->syncProxyRulePorts([...$compiled['http'], ...$compiled['stream'], ...self::httpsPortRules(), ...self::appLitePortRules()]);
    }

    /**
     * One allow per port a domain answers HTTPS on besides 443, in the shape of a custom rule.
     *
     * @return list<array{id: string, transport: string, listen_ip: string, listen_port: int, is_generated: bool}>
     */
    private static function httpsPortRules(): array
    {
        return array_map(
            static fn (int $port): array => ['id' => 'https-'.$port, 'transport' => 'tcp', 'listen_ip' => '*', 'listen_port' => $port, 'is_generated' => false],
            array_keys(HttpsPorts::held())
        );
    }

    /**
     * The firewall allow for the panel's Admin Area port (APP_LITE_AA_PORT, 8443 as in PanelAlpha 1.X) while the
     * engine fronts a panel; its 80/443 are the webserver's own and always open.
     *
     * @return list<array{id: string, transport: string, listen_ip: string, listen_port: int, is_generated: bool}>
     */
    private static function appLitePortRules(): array
    {
        return array_map(
            static fn (int $port): array => ['id' => 'app-lite-aa', 'transport' => 'tcp', 'listen_ip' => '*', 'listen_port' => $port, 'is_generated' => false],
            self::appLiteAaPorts()
        );
    }

    /**
     * The Admin Area port the 1.X front listens on (APP_LITE_AA_PORT), when that front is on and the port is its own.
     *
     * @return list<int>
     */
    private static function appLiteAaPorts(): array
    {
        if (! config('env.APP_LITE_PROXY_ENABLED')) {
            return [];
        }
        $port = Config::getIntValue('env.APP_LITE_AA_PORT');

        return self::isOwnAppLitePort($port) ? [$port] : [];
    }

    protected function proxyRulePorts(): ProxyRulePorts
    {
        return new ProxyRulePorts;
    }

    /**
     * stream {} content for the custom (non-generated) tcp/udp rules, the upstream resolved at run time as the http
     * rules' is: resolved at load, a stopped account's name fails the whole config, and an address changes on recreate.
     *
     * @psalm-param list<StreamRule> $streamRules
     */
    public static function streamConfig(array $streamRules, bool $listenIpv6 = false): string
    {
        $config = "# Stream (TCP/UDP) rules\n";

        foreach ($streamRules as $rule) {
            if ($rule['is_generated'] !== false) {
                continue;
            }
            $config .= self::streamServer($rule, $listenIpv6);
        }

        return $config;
    }

    /**
     * tcp is nginx's default; `udp` is the only transport parameter `listen` takes.
     *
     * @psalm-param StreamRule $rule
     */
    private static function streamServer(array $rule, bool $listenIpv6): string
    {
        $udp = $rule['transport'] === 'udp' ? ' udp' : '';
        $listen = self::listenDirectives($rule['listen_ip'], $rule['listen_port'], $udp, $listenIpv6);

        return <<<NGINX

upstream stream_proxy_{$rule['id']} {
    zone stream_upstreams 64k;
    resolver 127.0.0.54 valid=30s;
    server {$rule['upstream_host']}:{$rule['upstream_port']} resolve;
}

server {
    {$listen}
    proxy_pass stream_proxy_{$rule['id']};
}

NGINX;
    }
}
