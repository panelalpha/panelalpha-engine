<?php

namespace App\System\Services;

use App\Exceptions\WebserverConfigRejectedException;
use App\Exceptions\WebserverNotRunningException;
use App\Lib\Domains\MainDomainRename;
use App\Models\Domain;
use App\Models\User;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Services\Webserver\AbstractWebserver;
use App\System\Services\Webserver\Apache;
use App\System\Services\Webserver\CookieScope;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\LiteSpeedPhpCookieIsolation;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\PhpServer;
use App\System\Services\Webserver\ProxyServer;
use App\System\Services\Webserver\VhostLock;
use App\System\Services\Webserver\WebserverInterface;
use App\System\Services\Webserver\WebserverServers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Host webserver container (sites-http) and webserver.sh lifecycle.
 *
 * sites-http is the front on 80/443: the proxy server, nginx-proxy on a fresh install (`proxyServer()`). Behind it a
 * shared PHP server (`phpServer()`, `sites-backend`) may serve the PHP hosting sites; the per-domain and reload calls
 * below go to both, the front's own settings only to the front, LiteSpeed's to whichever webserver serves PHP.
 *
 * A customer may keep their webserver at the edge instead (`ProxyServer::isEdge()`): the edge server is then what
 * sites-http runs and what serves PHP sites, and nginx-proxy runs as `sites-proxy` on 127.0.0.1:8099 for Docker
 * projects and the panel only. Both are then domain drivers, so a domain gets its vhost from each.
 */
class Webserver implements WebserverInterface
{
    /** A finished switch's report, keyed by when it started (see getLatestChangeWebserverInfo()). */
    public const CHANGE_INFO_CACHE_PREFIX = 'webserver-change:';

    public const CHANGE_INFO_CACHE_SECONDS = 86400;

    /** `exit_code` of a run whose process is gone without one (killed, or the host restarted), with `interrupted`. */
    public const INTERRUPTED_EXIT_CODE = -1;

    protected static ?string $currentWebserver = null;

    protected static ?string $currentPhpServer = null;

    protected static ?bool $edge = null;

    /** Set by the constructor, so a double that replaces the reload path without a host is not an error. */
    private bool $hosted = false;

    /** The whole output of the last `nginx -t`, for naming the domain it stopped at. */
    private string $lastNginxTestOutput = '';

    public function __construct(
        private EngineSystem $system,
    ) {
        $this->hosted = true;
    }

    public function isRunning(): bool
    {
        return $this->system->isComposeServiceRunning('sites-http');
    }

    /** Whether the internal nginx-proxy runs behind an edge server (Docker projects and the panel only). */
    public function isInternalProxyRunning(): bool
    {
        return ! $this->edgeMode() || $this->system->isComposeServiceRunning(ProxyServer::INTERNAL_SERVICE);
    }

    /** The service a route reload needs that is not running (`sites-http`, or `sites-proxy` behind an edge server). */
    public function routingProxyDown(): ?string
    {
        if (! $this->isRunning()) {
            return 'sites-http';
        }

        return $this->isInternalProxyRunning() ? null : ProxyServer::INTERNAL_SERVICE;
    }

    /**
     * Whether the webserver on 80/443 is a customer's own edge server rather than nginx-proxy. The host state says so,
     * and both of its links must: `docker-compose.yml-proxy-internal` includes nginx-proxy, which only happens while it
     * works behind the edge, and the front is one of the edge servers. An engine fronted by Apache from before the
     * nginx-proxy front (no internal link) is not an edge, and neither is nginx-proxy beside an internal link a failed
     * or interrupted switch left: nginx-proxy would then render as an edge server and as the internal proxy at once.
     */
    public function isEdge(): bool
    {
        if (! $this->hosted) {
            return false;
        }
        if (self::$edge !== null) {
            return self::$edge;
        }

        return self::$edge = ProxyServer::internalFromEngineDir($this->system->engineDirPath()) === ProxyServer::NGINX_PROXY
            && ProxyServer::isEdge($this->getCurrentWebserver());
    }

    /** Whether an nginx-proxy vhost file exists for the domain, whichever webserver driver is selected. */
    public function domainExists(string $domainName): bool
    {
        return (new NginxProxy($this->system))->domainConfigExists($domainName);
    }

    /**
     * The webserver slug without the static memo, for callers that must see a
     * `change-webserver` that happened inside one process.
     */
    public function detectWebserver(): string
    {
        self::forgetDetected();

        return $this->getCurrentWebserver();
    }

    /**
     * Forget what this process read about the proxy server, the PHP webserver and edge mode. A queue worker lives
     * across a `webserver.sh --php-webserver` or `--proxy-server` switch: without this, a project it creates afterwards gets the PHP stack of the
     * webserver before the switch and no vhost in the shared one, while nginx-proxy (which reads the link afresh)
     * already routes the site there.
     */
    public static function forgetDetected(): void
    {
        self::$currentWebserver = null;
        self::$currentPhpServer = null;
        self::$edge = null;
    }

    /**
     * The proxy server: the webserver on 80/443, what sites-http runs. A request goes proxy server -> PHP webserver
     * -> PHP; it is always nginx-proxy, except on an engine fronted by another webserver its update has not moved yet.
     */
    public function proxyServer(): string
    {
        return $this->getCurrentWebserver();
    }

    /**
     * {@see isEdge()}, false for a double built without a host: a stand-in that replaces the reload path has no engine
     * directory to read the host state from, and must not fail on that.
     */
    private function edgeMode(): bool
    {
        return $this->hosted && $this->isEdge();
    }

    /** The internal nginx-proxy's driver, or null while nginx-proxy is itself the front. */
    public function internalProxyDriver(): ?NginxProxy
    {
        if (! $this->edgeMode()) {
            return null;
        }

        return (new NginxProxy($this->system))->internal();
    }

    /**
     * The PHP webserver, as the API and webserver.sh --php-webserver name it: `account` (Apache in each account
     * container) or the shared apache, nginx, litespeed or openlitespeed behind the proxy server. An engine whose
     * front still serves PHP itself names that front.
     */
    public function phpWebserver(): string
    {
        $serving = $this->phpServingWebserver();

        return $serving === 'nginx-proxy' ? PhpServer::ACCOUNT : $serving;
    }

    /**
     * PHP, what runs it in the account container behind the PHP webserver: php-fpm, or lsphp for the LiteSpeed
     * family, and the versions an account can choose. Each site's own version is in its domain's `php_version`.
     *
     * @return array{runtime: string, versions: list<string>}
     */
    public function phpRuntime(): array
    {
        try {
            $versions = array_values($this->system->php()->listAvailablePhpVersions());
        } catch (\Throwable) {
            $versions = [];
        }

        return ['runtime' => $this->isLiteSpeed() ? 'lsphp' : 'php-fpm', 'versions' => $versions];
    }

    /**
     * The shared PHP server behind the front, or `account` (Apache in each account container). Only nginx-proxy
     * fronts one: an engine still fronted by another webserver serves its PHP sites itself.
     */
    public function phpServer(): string
    {
        if ($this->getCurrentWebserver() !== 'nginx-proxy') {
            return PhpServer::ACCOUNT;
        }

        return self::$currentPhpServer ??= PhpServer::fromEngineDir($this->system->engineDirPath());
    }

    public function hasSharedPhpServer(): bool
    {
        return PhpServer::isShared($this->phpServer());
    }

    /**
     * The webserver whose driver serves PHP hosting sites, which decides the account's PHP stack: the shared PHP
     * server when there is one, else the front (nginx-proxy = Apache in the account container).
     */
    public function phpServingWebserver(): string
    {
        $phpServer = $this->phpServer();

        return PhpServer::isShared($phpServer) ? $phpServer : $this->getCurrentWebserver();
    }

    /** The shared PHP server's driver, or null when PHP sites are served by the front or the account containers. */
    public function phpServerDriver(): ?WebserverInterface
    {
        if (! $this->hasSharedPhpServer()) {
            return null;
        }
        $driver = $this->driver($this->phpServer());

        return $driver instanceof AbstractWebserver ? $driver->placeBehindFront() : $driver;
    }

    /** The driver LiteSpeed's own settings, cache and admin password belong to: the PHP server's, else the front's. */
    public function phpDriver(): WebserverInterface
    {
        return $this->phpServerDriver() ?? $this->driver();
    }

    /**
     * The front's driver and, behind it, the shared PHP server's and the internal nginx-proxy's, for the calls that
     * render or drop a domain's configuration or reload it. A Docker or git project's domain never reaches the shared
     * PHP server, so it is left out; the front always gets it, and at the edge the front is what routes it inward.
     *
     * @return list<WebserverInterface>
     */
    private function domainDrivers(?Domain $domain = null): array
    {
        $drivers = [$this->driver()];
        $backend = $this->phpServerDriver();
        if ($backend !== null && ($domain === null || PhpServer::servesUser($domain->getUser()))) {
            $drivers[] = $backend;
        }
        $internal = $this->internalProxyDriver();
        if ($internal !== null) {
            $drivers[] = $internal;
        }

        return $drivers;
    }

    public function getCurrentWebserver(): string
    {
        if (self::$currentWebserver !== null) {
            return self::$currentWebserver;
        }

        $webserver = $this->webserverFromComposeOverride() ?? $this->webserverFromContainerLabels();
        self::$currentWebserver = $webserver;

        return $webserver;
    }

    /** For messages: "runs apache", or "serves PHP sites with nginx behind nginx-proxy" when a shared PHP server does. */
    public function describePhpServing(): string
    {
        return $this->hasSharedPhpServer()
            ? "serves PHP sites with {$this->phpServer()} behind {$this->getCurrentWebserver()}"
            : "runs {$this->getCurrentWebserver()}";
    }

    /** LiteSpeed or OpenLiteSpeed: the only webservers with a LiteSpeed cache and config entries. */
    public function isLiteSpeed(): bool
    {
        return in_array($this->phpServingWebserver(), ['litespeed', 'openlitespeed'], true);
    }

    /** The label in docker-compose.yml-webserver, lowercased, or null when there is none. */
    private function webserverFromComposeOverride(): ?string
    {
        $composeWebserverFile = $this->system->engineDirPath().'/docker-compose.yml-webserver';
        if (file_exists($composeWebserverFile)) {
            $contents = @file_get_contents($composeWebserverFile);
            if (is_string($contents)) {
                if (preg_match('/com\.panelalpha\.webserver\s*=\s*([a-z0-9_\-]+)/i', $contents, $m)) {
                    return strtolower($m[1]);
                }
            }
        }

        return null;
    }

    private function webserverFromContainerLabels(): string
    {
        $response = $this->system->exec(Privileged::compose($this->system->composeFilePath())->serviceContainers('sites-http'));

        /** @var ?object{Labels: string} $result */
        $result = json_decode($response);
        if ($result === null) {
            throw new \Exception('Could not parse docker compose response');
        }

        $labels = explode(',', $result->Labels);

        return self::webserverLabel($labels);
    }

    /** @param  array<string>  $labels */
    private static function webserverLabel(array $labels): string
    {
        $webserver = 'unknown';
        foreach ($labels as $label) {
            if (Str::startsWith($label, 'com.panelalpha.webserver=')) {
                $webserver = Str::after($label, 'com.panelalpha.webserver=');
                break;
            }
        }

        return $webserver;
    }

    public function driver(?string $slug = null): WebserverInterface
    {
        $front = $slug === null || $slug === self::$currentWebserver;
        $slug ??= $this->getCurrentWebserver();

        $driver = match ($slug) {
            'litespeed' => new Litespeed($this->system),
            'openlitespeed' => new Openlitespeed($this->system),
            'apache' => new Apache($this->system),
            'nginx' => new Nginx($this->system),
            'nginx-proxy' => new NginxProxy($this->system),
            default => throw new \Exception("Invalid webserver: {$slug}"),
        };

        // An edge server is the front: it also renders one generic vhost per Docker project and one for the panel,
        // each forwarding to the internal nginx-proxy. Any other use of the driver (the shared PHP server behind
        // nginx-proxy, a 1.x front before its update) is not the edge.
        $driver->edge($front && $this->edgeMode());

        return $driver;
    }

    /**
     * The proxy server's driver details (`name`, `version`, `slug`) and the request flow's three names: `proxy_server`,
     * `php_webserver` and `php`. `metadata` holds the (Open)LiteSpeed panel facts of whichever serves PHP. `servers` is
     * each webserver container of the mode, with its state, version and ports ({@see WebserverServers}).
     */
    public function getDetails(): array
    {
        $details = $this->driver()->getDetails();
        $backend = $this->phpServerDriver();
        if ($backend !== null) {
            $backendDetails = $backend->getDetails();
            $details['metadata'] = $backendDetails['metadata'] ?? [];
            // The stack, not only the proxy server: "Nginx + Apache" read as Apache in each account container on an
            // engine whose PHP sites a shared nginx or OpenLiteSpeed serves.
            $details['name'] = 'Nginx + '.$backendDetails['name'];
        }

        // WebserverDetailsSchema says `metadata` is an object; a PHP [] encodes as a JSON array, which breaks clients
        // generated from the spec.
        $details['metadata'] = (object) ($details['metadata'] ?? []);

        return [
            ...$details,
            'proxy_server' => $this->proxyServer(),
            'proxy_server_choices' => ProxyServer::choices(),
            'edge_mode' => $this->isEdge(),
            'php_webserver' => $this->phpWebserver(),
            'php' => $this->phpRuntime(),
            'servers' => $this->servers(),
        ];
    }

    /**
     * The webservers that run on the host, one entry per container, a stopped or missing one as such.
     *
     * @return list<array<string, mixed>>
     */
    public function servers(): array
    {
        return (new WebserverServers($this->system, $this))->list();
    }

    public function resetWebPanelPassword(): string
    {
        return $this->phpDriver()->resetWebPanelPassword();
    }

    public function updateConfig(string $name, string $value): void
    {
        $this->phpDriver()->updateConfig($name, $value);
    }

    public function rebuildDomainConfig(Domain $domain): void
    {
        VhostLock::run(function () use ($domain): void {
            if (! VhostLock::stillStored($domain)) {
                return;
            }
            foreach ($this->domainDrivers($domain) as $driver) {
                $driver->rebuildDomainConfig($domain);
            }
        });
    }

    /**
     * The file the project's vhosts name as PHP's prepend where LiteSpeed serves PHP, written again as root's: PHP fails
     * every request without it, and a replaced or handed-over home has another one, the account's, or none.
     */
    public function keepCookieIsolationPrepend(User $user): void
    {
        $this->cookieIsolatingDriver($user)?->writeCookieIsolationPrepend($user);
    }

    /**
     * The project's vhosts rendered again after its open_basedir may have changed: where LiteSpeed serves PHP, a vhost
     * names the cookie isolation prepend only while open_basedir lets PHP open it.
     */
    public function followOpenBasedir(User $user): void
    {
        $driver = $this->cookieIsolatingDriver($user);
        $domain = $user->getDomains()[0] ?? null;
        if ($driver === null || $domain === null) {
            return;
        }
        VhostLock::run(static fn () => $driver->rebuildDomainConfig($domain));
        $this->system->reloadWebserver();
    }

    /** The driver whose vhosts give this project's PHP the prepend; null when no webserver here does. */
    private function cookieIsolatingDriver(User $user): Litespeed|Openlitespeed|null
    {
        if ($user->getTemplate() === 'dind' || ! $this->isLiteSpeed()
            || ! LiteSpeedPhpCookieIsolation::isNeeded(CookieScope::forAccount($user))) {
            return null;
        }
        $driver = $this->phpDriver();

        return $driver instanceof Litespeed || $driver instanceof Openlitespeed ? $driver : null;
    }

    /**
     * One project's sites on the front, which a PHP webserver switch asks of each project as it finishes: a site is
     * down only while its own project is rebuilt, not until the whole fleet is. The PHP backend is left out, since the
     * project's rebuild has just rendered and reloaded it; a whole-host rewrite of a shared (Open)LiteSpeed backend per
     * project would restart it for every one of them.
     */
    public function routeOnFront(Domain ...$domains): void
    {
        $front = $this->driver();
        if ($domains === [] || ($front instanceof AbstractWebserver && $front->rewritesEverySite())) {
            return;
        }
        $internal = $this->internalProxyDriver();
        foreach ($domains as $domain) {
            VhostLock::run(static function () use ($domain, $front, $internal): void {
                if (! VhostLock::stillStored($domain)) {
                    return;
                }
                $front->rebuildDomainConfig($domain);
                $internal?->rebuildDomainConfig($domain);
            });
        }
        $this->reloadRouting();
    }

    /**
     * @param  ?array<Domain>  $domains
     */
    public function rebuildConfig(?array $domains = null): void
    {
        foreach ($this->domainDrivers() as $driver) {
            $driver->rebuildConfig($domains);
        }
    }

    /**
     * A certificate or an ACME challenge of $domain made visible. Only the front (and, behind an edge, the internal
     * proxy on the extra HTTPS ports) answers ACME and terminates TLS; a shared PHP server behind the front does
     * neither, so it is neither rendered nor restarted here. On (Open)LiteSpeed that restart takes seconds, and an
     * issuance publishes three times, which outruns the panel's 30-second wait for the engine.
     *
     * Under {@see VhostLock}, as the other vhost writers: an order that loaded the domain before a rename or delete
     * removed its row writes no vhost back for the old name.
     */
    public function publishCertificate(Domain $domain): void
    {
        VhostLock::run(function () use ($domain): void {
            if (! VhostLock::stillStored($domain)) {
                return;
            }
            $front = $this->driver();
            $front->rebuildDomainConfig($domain);
            $front->reload();
            // Behind an edge, the internal proxy still terminates TLS on the extra HTTPS ports (8443 and its siblings).
            $internal = $this->internalProxyDriver();
            if ($internal !== null) {
                $internal->rebuildDomainConfig($domain);
                $this->reloadPhpServer($internal);
            }
        });
    }

    /**
     * @param  ?array<Domain>  $domains
     */
    public function rebuildAfterDomainsRemoved(?array $domains = null): void
    {
        foreach ($this->domainDrivers() as $driver) {
            $driver->rebuildAfterDomainsRemoved($domains);
        }
    }

    public function reload(bool $rebindIpListeners = false): void
    {
        $this->driver()->reload($rebindIpListeners);
        $backend = $this->phpServerDriver();
        if ($backend !== null) {
            $this->reloadPhpServer($backend);
        }
        $internal = $this->internalProxyDriver();
        if ($internal !== null) {
            $this->reloadPhpServer($internal);
        }
    }

    /**
     * A PHP server not started yet (webserver.sh and the update render its configuration before they start it) reads
     * the configuration when it starts, so a failed reload is only logged; the front's reload above still throws, and
     * so does a running server the reload left down, since every PHP site is down with it.
     */
    private function reloadPhpServer(WebserverInterface $backend): void
    {
        try {
            $backend->reload();
        } catch (WebserverNotRunningException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('The shared PHP server could not be reloaded; it reads the new configuration when it starts: '
                .Str::limit($e->getMessage(), 200));
        }
    }

    /**
     * Applies a routing change. Behind an edge server the internal nginx-proxy routes the Docker projects (the edge
     * only forwards to it), so it is reloaded first: a reload of the edge alone would leave a moved route where it was.
     */
    public function reloadRouting(): void
    {
        $this->internalProxyDriver()?->reloadRouting();
        $this->driver()->reloadRouting();
    }

    public function needsIpListenerRebind(): bool
    {
        return $this->driver()->needsIpListenerRebind();
    }

    public function restart(): void
    {
        $this->driver()->restart();
    }

    public function addDomain(Domain $domain, bool $render = true): void
    {
        foreach ($this->domainDrivers($domain) as $driver) {
            if (! $render && $driver instanceof AbstractWebserver && $driver->rewritesEverySite()) {
                continue;
            }
            $driver->addDomain($domain);
        }
    }

    /**
     * @return array<string>
     */
    public function listDomains(): array
    {
        return $this->driver()->listDomains();
    }

    /**
     * @param  bool  $render  false while a main domain rename is under way: it renders the host once, after its rows are
     *                        swapped ({@see MainDomainRename}).
     */
    public function deleteDomainConfig(string $domainName, bool $render = true): void
    {
        foreach ($this->domainDrivers() as $driver) {
            if (! $render && $driver instanceof AbstractWebserver && $driver->rewritesEverySite()) {
                continue;
            }
            $driver->deleteDomainConfig($domainName);
        }
        $this->deleteFromIdleServers([$domainName]);
    }

    /**
     * @param  array<string>  $domainNames
     */
    public function deleteDomainsConfigs(array $domainNames): void
    {
        foreach ($this->domainDrivers() as $driver) {
            $driver->deleteDomainsConfigs($domainNames);
        }
        $this->deleteFromIdleServers($domainNames);
    }

    /** The webservers that keep per-domain vhost files; only the running ones read theirs. */
    private const VHOST_SERVERS = ['apache', 'nginx', 'litespeed', 'openlitespeed'];

    /**
     * A webserver switched off keeps the vhost files it had, so a name deleted meanwhile is removed from its directory
     * too, or switching back would bring a deleted site back. Files only: a webserver that is not running is not
     * reloaded, and one whose directory was never made has nothing to remove.
     *
     * @param  array<string>  $domainNames
     */
    private function deleteFromIdleServers(array $domainNames): void
    {
        foreach ($this->idleServers() as $slug => $driver) {
            try {
                $driver->deleteDomainsConfigs($domainNames);
            } catch (\Throwable $e) {
                Log::info("The {$slug} vhost files of a deleted domain were not removed: ".$e->getMessage());
            }
        }
    }

    /** @return array<string, WebserverInterface> the vhost-keeping webservers that are not running, by slug */
    protected function idleServers(): array
    {
        $running = [];
        foreach ($this->domainDrivers() as $driver) {
            if ($driver instanceof AbstractWebserver) {
                $running[] = $driver->slug();
            }
        }
        $idle = [];
        foreach (array_diff(self::VHOST_SERVERS, $running) as $slug) {
            $idle[$slug] = $this->driver($slug);
        }

        return $idle;
    }

    public function deleteDomainLogsDir(string $domainName): void
    {
        foreach ($this->domainDrivers() as $driver) {
            $driver->deleteDomainLogsDir($domainName);
        }
    }

    /**
     * @param  array<string>  $domainNames
     */
    public function deleteDomainsLogsDirs(array $domainNames): void
    {
        foreach ($this->domainDrivers() as $driver) {
            $driver->deleteDomainsLogsDirs($domainNames);
        }
    }

    public function toggleModsecurity(): void
    {
        $this->driver()->toggleModsecurity();
    }

    public function toggleLscache(): void
    {
        $this->phpDriver()->toggleLscache();
    }

    /**
     * `started_at` is the mtime of `pid`, the one file a run writes once, at its start; the `latest` symlink's
     * own time moves whenever it is re-pointed.
     *
     * @return ?array{
     *   started_at: ?int,
     *   finished_at: ?int,
     *   pid: ?int,
     *   exit_code: ?int,
     *   interrupted: bool,
     *   tail_stdout: ?string,
     *   tail_stderr: ?string,
     *   from_version: ?string,
     *   to_version: ?string,
     *   logs_path: string
     * }
     */
    public function getLatestChangeWebserverInfo(): ?array
    {
        $latestLink = '/opt/panelalpha/log/change-webserver/latest';
        $fs = $this->system->filesystem();

        // A finished run's files no longer change, and each read is a call to the root broker: it is read once, then
        // found by the time its pid file was written, which a new run (from the API or a shell) writes anew.
        $startedAt = $fs->mtime("$latestLink/pid");
        $key = $startedAt === null ? null : self::CHANGE_INFO_CACHE_PREFIX.$startedAt;
        $cached = $key === null ? null : Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $info = $this->readLatestChange($latestLink);
        if ($key !== null && $info !== null && self::finishedAWhileAgo($info)) {
            Cache::put($key, $info, self::CHANGE_INFO_CACHE_SECONDS);
        }

        return $info;
    }

    /**
     * The script writes exit_code, then one last line to stdout: a run read in the same moments is read again.
     *
     * @param  array{finished_at: ?int, exit_code: ?int}  $info
     */
    private static function finishedAWhileAgo(array $info): bool
    {
        return $info['exit_code'] !== null && $info['finished_at'] !== null && $info['finished_at'] <= time() - 5;
    }

    /**
     * @return ?array{
     *   started_at: ?int,
     *   finished_at: ?int,
     *   pid: ?int,
     *   exit_code: ?int,
     *   interrupted: bool,
     *   tail_stdout: ?string,
     *   tail_stderr: ?string,
     *   from_version: ?string,
     *   to_version: ?string,
     *   logs_path: string
     * }
     */
    private function readLatestChange(string $latestLink): ?array
    {
        $fs = $this->system->filesystem();
        if (! $fs->directoryExists($latestLink)) {
            return null;
        }

        $pidFile = "$latestLink/pid";
        $exitCodeFile = "$latestLink/exit_code";
        $stdoutFile = "$latestLink/stdout";
        $stderrFile = "$latestLink/stderr";
        $fromVersionFile = "$latestLink/from_version";
        $toVersionFile = "$latestLink/to_version";

        $pid = $fs->cat($pidFile);
        $exitCode = $fs->cat($exitCodeFile);

        $tailStdout = $fs->tail($stdoutFile, 2);
        if ($tailStdout) {
            $tailStdout = preg_replace('/\x1B\[[0-9;]*[mK]/', '', $tailStdout);
        }
        $tailStderr = $fs->tail($stderrFile, 2);
        if ($tailStderr) {
            $tailStderr = preg_replace('/\x1B\[[0-9;]*[mK]/', '', $tailStderr);
        }

        $info = [
            'started_at' => $fs->mtime($pidFile),
            'finished_at' => $fs->mtime($exitCodeFile),
            'pid' => (is_numeric($pid) ? (int) $pid : null),
            'exit_code' => (is_numeric($exitCode) ? (int) $exitCode : null),
            'interrupted' => false,
            'tail_stdout' => $tailStdout,
            'tail_stderr' => $tailStderr,
            'from_version' => $fs->cat($fromVersionFile),
            'to_version' => $fs->cat($toVersionFile),
            'logs_path' => $latestLink,
        ];

        // The exit code is written by the run's own shell as it ends: killed, or stopped by a restart of the host, it
        // never is, and the run would read as in progress for good.
        if ($info['exit_code'] === null && $info['pid'] !== null && ! $this->isChangeWebserverScriptRunning()) {
            $exitCodeWrittenSinceFirstRead = $fs->cat($exitCodeFile);
            if (is_numeric($exitCodeWrittenSinceFirstRead)) {
                $info['exit_code'] = (int) $exitCodeWrittenSinceFirstRead;
                $info['finished_at'] = $fs->mtime($exitCodeFile);
            } else {
                $info['interrupted'] = true;
                $info['exit_code'] = self::INTERRUPTED_EXIT_CODE;
                $info['finished_at'] = $fs->mtime($stdoutFile) ?? $info['started_at'];
            }
        }

        return $info;
    }

    public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
    {
        $process = $this->system->runProcess(
            Privileged::host()->changeWebserver($this->system->engineDirPath(), $newWebserver, $serialNumber)
        );

        if ($process->getExitCode() !== 0) {
            self::refuseWhileAnotherChangeRuns($process->getOutput().$process->getErrorOutput());
            $message = 'Failed to run change webserver script: ';
            $message .= ($process->getErrorOutput() ?: $process->getOutput());
            $message .= ' (exit code '.(string) $process->getExitCode().')';
            throw new \Exception($message);
        }
    }

    /**
     * webserver.sh holds a lock for the whole switch. Two requests at once both find no switch running, and the second
     * script stops at that lock: a conflict, the 409 a request that finds one running gets, not a 500.
     *
     * @throws ConflictHttpException
     */
    private static function refuseWhileAnotherChangeRuns(string $output): void
    {
        if (str_contains($output, 'Another instance is already running')) {
            throw new ConflictHttpException('Change webserver script is already running');
        }
    }

    /** Runs `webserver.sh --proxy-server` on the host, which switches the server on 80/443. */
    public function runChangeProxyServerScript(string $proxyServer, ?string $serialNumber = null): void
    {
        $process = $this->system->runProcess(
            Privileged::host()->changeProxyServer($this->system->engineDirPath(), $proxyServer, $serialNumber)
        );

        if ($process->getExitCode() !== 0) {
            self::refuseWhileAnotherChangeRuns($process->getOutput().$process->getErrorOutput());
            $message = 'Failed to run change proxy server script: ';
            $message .= ($process->getErrorOutput() ?: $process->getOutput());
            $message .= ' (exit code '.(string) $process->getExitCode().')';
            throw new \Exception($message);
        }
    }

    /**
     * Whether `change-webserver $webserver` would change nothing. In edge mode the edge server is both the front and
     * the PHP webserver, so only it is active; otherwise nginx-proxy is the front and `$webserver` names the PHP
     * server (`nginx-proxy` = Apache in each account container). False when the state cannot be read: the switch then
     * repairs whatever is wrong.
     */
    public function isActive(string $webserver): bool
    {
        try {
            $proxyServer = $this->detectWebserver();
            if (! $this->isRunning() || $this->topologyProblem() !== null) {
                return false;
            }

            // Edge mode: the edge server is both the front and the PHP webserver, so only it is active.
            if (ProxyServer::isEdge($proxyServer)) {
                return $webserver === $proxyServer;
            }

            if ($proxyServer !== 'nginx-proxy') {
                return false;
            }

            $phpServer = $this->phpServer();
            if ($phpServer !== ($webserver === 'nginx-proxy' ? PhpServer::ACCOUNT : $webserver)) {
                return false;
            }

            return $this->phpServerRunsAsLinked($phpServer);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A switch whose rollback failed too can leave a shared PHP webserver running behind `account`, none behind a
     * shared one, or another shared one than the link names (link openlitespeed, litespeed on 127.0.0.1:8098).
     * Switching again is what puts that right, so none of these is "already active".
     */
    private function phpServerRunsAsLinked(string $phpServer): bool
    {
        $backendRunning = $this->system->isComposeServiceRunning(PhpServer::SERVICE);
        if (! PhpServer::isShared($phpServer)) {
            return ! $backendRunning;
        }

        return $backendRunning && PhpServer::runningFromListing(
            $this->system->exec(Privileged::docker()->containersLabelled(PhpServer::LABEL))
        ) === [$phpServer];
    }

    /**
     * What the webserver containers have that the host state does not say, after a proxy-server switch that was
     * interrupted (the host restarted, or the run was killed): null when they match, or when they cannot be read.
     * webserver.sh writes the links before it swaps the containers, so they may name nginx-proxy in front while the
     * edge server still holds 80/443, or leave the internal nginx-proxy of edge mode running beside the front, so
     * the links alone cannot be taken for the state.
     */
    public function topologyProblem(): ?string
    {
        try {
            $containers = (new WebserverServers($this->system, $this))->containers();
            if ($containers === null) {
                return null;
            }
            $front = $this->getCurrentWebserver();
            $fronts = [];
            $internal = ['present' => false, 'running' => false];
            foreach ($containers as $container) {
                if ($container['service'] === WebserverServers::FRONT_SERVICE && $container['state'] === 'running') {
                    $fronts[$container['slug'] ?? 'unknown'] = true;
                }
                if ($container['service'] === ProxyServer::INTERNAL_SERVICE) {
                    $internal['present'] = true;
                    $internal['running'] = $internal['running'] || $container['state'] === 'running';
                }
            }
            $fronts = array_keys($fronts);
            if ($fronts !== [] && $fronts !== [$front]) {
                return "'{$front}' is chosen for 80/443, but '".implode("', '", $fronts)."' holds them";
            }
            if ($this->isEdge()) {
                return $internal['running'] ? null : "the internal nginx-proxy does not run behind '{$front}'";
            }

            return $internal['present'] ? 'an internal nginx-proxy container is left from edge mode, on the ports the front needs' : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether `webserver.sh --proxy-server $proxyServer` would change nothing: that server is the front, the PHP
     * webserver it implies is the same, and the internal nginx-proxy runs exactly when it should.
     */
    public function isProxyServerActive(string $proxyServer): bool
    {
        try {
            if (! $this->isRunning() || $this->proxyServer() !== $proxyServer || $this->topologyProblem() !== null) {
                return false;
            }
            if ($this->phpWebserver() !== ProxyServer::phpWebserverFor($proxyServer, $this->phpServer()) || ! $this->isInternalProxyRunning()) {
                return false;
            }

            // Behind nginx-proxy the PHP webserver the link names has to run too, as for PUT /system/php-webserver.
            return $this->isEdge() || $this->phpServerRunsAsLinked($this->phpServer());
        } catch (\Throwable) {
            return false;
        }
    }

    public function isChangeWebserverScriptRunning(): bool
    {
        $latestLink = '/opt/panelalpha/log/change-webserver/latest';
        $fs = $this->system->filesystem();
        if (! $fs->directoryExists($latestLink)) {
            return false;
        }

        $pid = trim((string) $fs->cat("$latestLink/pid"));
        if (! ctype_digit($pid) || (int) $pid < 1) {
            return false;
        }
        // A run that wrote its exit code is over, and one from before the host last started cannot be running: its
        // pid may belong to another process by now, and the switch would read as running for good.
        if (is_numeric(trim((string) $fs->cat("$latestLink/exit_code"))) || $this->startedBeforeBoot($fs->mtime("$latestLink/pid"))) {
            return false;
        }

        $process = $this->system->runProcess(Privileged::host()->processExists((int) $pid));

        return $process->getExitCode() === 0;
    }

    private function startedBeforeBoot(?int $startedAt): bool
    {
        $booted = $this->hostBootedAt();

        // A few seconds' slack: uptime and file times are read from different clocks' roundings.
        return $startedAt !== null && $booted !== null && $startedAt < $booted - 5;
    }

    /** When the host last started, from /proc/uptime, which is not namespaced, so it is the host's; null unread. */
    protected function hostBootedAt(): ?int
    {
        $raw = is_readable('/proc/uptime') ? (string) @file_get_contents('/proc/uptime') : '';

        return preg_match('/^(\d+)/', $raw, $m) === 1 ? time() - (int) $m[1] : null;
    }

    /**
     * Follows the certificates proxy rules on 443 name, which certbot or an administrator change outside the
     * engine. True when nginx was reloaded.
     */
    public function refreshProxyRuleCertificates(): bool
    {
        $driver = $this->driver();
        if (! $driver instanceof NginxProxy || ! $driver->refreshProxyRuleCertificates()) {
            return false;
        }
        $driver->reloadRouting();

        return true;
    }

    /** The default servers and firewall allows of the ports domains answer HTTPS on besides 443; only nginx-proxy has any. */
    public function applyHttpsPorts(): void
    {
        $driver = $this->driver();
        if ($driver instanceof NginxProxy) {
            $driver->applyHttpsPorts();
        }
    }

    public function rebuildDomains(): void
    {
        $this->renderConfiguration(true);
    }

    /**
     * The vhosts of one project's domains, on every webserver that renders them, after a change only those vhosts
     * show: a suspend or unsuspend (each driver renders `suspended` into the domain's own vhost). Rendering every
     * site of a host with many domains can outlast the panel's 30-second wait for the engine.
     * A webserver that rewrites every site from one file (the (Open)LiteSpeed pair) renders that file once.
     *
     * Each domain is written under {@see VhostLock}, as every other vhost change is: a PHP version change or a rename
     * rendering the same vhost meanwhile reads the status under the lock, so whichever writes last writes the status
     * saved last. A domain removed meanwhile is not written back.
     */
    public function rebuildProjectDomains(Domain ...$domains): void
    {
        $whole = [];
        foreach ($domains as $domain) {
            VhostLock::run(function () use ($domain, &$whole): void {
                if (! VhostLock::stillStored($domain)) {
                    return;
                }
                foreach ($this->domainDrivers($domain) as $driver) {
                    if ($driver instanceof AbstractWebserver && $driver->rewritesEverySite()) {
                        $whole[spl_object_id($driver)] = $driver;

                        continue;
                    }
                    $driver->rebuildDomainConfig($domain);
                }
            });
        }
        foreach ($whole as $driver) {
            VhostLock::run(static fn () => $driver->rebuildConfig());
        }
    }

    /**
     * Every webserver's main configuration and every domain's vhost, for the mode the host state names. With $reload
     * each is reloaded; without it the configuration is only written, which is what a switch between the proxy servers
     * wants: the front is started on it a moment later, and the container it replaces cannot read it.
     */
    public function renderConfiguration(bool $reload = false): void
    {
        foreach ($this->domainDrivers() as $index => $driver) {
            $driver->rebuildConfig();
            if (! $reload) {
                continue;
            }
            // domainDrivers() names the front first; a front reload that fails throws, the others only log.
            if ($index === 0) {
                $driver->reload();
            } else {
                $this->reloadPhpServer($driver);
            }
        }
    }

    /**
     * Restarts sites-http from the host (an in-container restart exits PID 1), refused while `nginx -t` fails, which
     * would crash-loop it; what nginx said names every account's paths, so only the log gets it.
     *
     * $service is the internal nginx-proxy (`sites-proxy`) while an edge server is the front.
     */
    public function restartWebserverContainerFromHost(string $service = 'sites-http'): void
    {
        if ($this->webserverConfigProblem($service) !== null) {
            throw new \Exception(
                "Refusing to restart {$service}: the rendered configuration does not pass `nginx -t`. "
                .'The running container is left as it is, so sites keep serving. '
                .'What nginx said is in the engine log.'
            );
        }

        $this->system->runProcessOnHost(
            Privileged::compose($this->system->composeFilePath())->restart($service)
        );
    }

    /** How long the config test may take before it counts as "could not ask". */
    private const CONFIG_TEST_TIMEOUT = 20;

    /**
     * `nginx -t`'s verdict when it fails, run inside the container that reads the config so vhost paths resolve as the
     * webserver's do; null when the config passes, the webserver is not nginx, or the test could not run.
     */
    private function webserverConfigProblem(string $service = 'sites-http'): ?string
    {
        $internal = $service === ProxyServer::INTERNAL_SERVICE;
        try {
            $webserver = $internal ? 'nginx-proxy' : $this->detectWebserver();
        } catch (\Throwable $e) {
            return null;
        }
        if (! in_array($webserver, ['nginx', 'nginx-proxy'], true)) {
            return null;
        }

        return $this->nginxConfigProblem($service, $webserver);
    }

    /**
     * Before an nginx reload: the reload itself only signals the master, which refuses a config it cannot load and
     * keeps the old one, so the reload "succeeds" while nothing written since is served. A test that cannot run
     * (a stopped container) does not refuse; the reload then fails or is deferred.
     *
     * $service is the internal nginx-proxy (`sites-proxy`) while an edge server is the front.
     *
     * @throws WebserverConfigRejectedException
     */
    public function assertNginxConfigAccepted(string $service = 'sites-http'): void
    {
        $webserver = $service === ProxyServer::INTERNAL_SERVICE ? 'nginx-proxy' : 'nginx';
        $problem = $this->nginxConfigProblem($service, $webserver);
        $repaired = [];
        while ($problem !== null && count($repaired) < self::MAX_VHOSTS_REPAIRED_PER_TEST) {
            $name = self::domainNamedByNginxVerdict($this->lastNginxTestOutput);
            if ($name === null || ! $this->renderAgainTheDomainNamedIn($this->lastNginxTestOutput, $repaired)) {
                break;
            }
            $repaired[] = $name;
            $problem = $this->nginxConfigProblem($service, $webserver);
        }
        if ($problem !== null) {
            Log::error('Webserver reload not sent: the rendered configuration does not pass `nginx -t`; '
                .'the change is saved but not served until the configuration is fixed.', ['service' => $service]);

            throw new WebserverConfigRejectedException;
        }
    }

    /**
     * `nginx -t` in $service ({@see ProxyServer::INTERNAL_SERVICE} behind an edge): nginx's whole output when it
     * refuses the configuration, null when it accepts it or the test could not run.
     */
    public function nginxConfigRefusal(string $service = 'sites-http'): ?string
    {
        $webserver = $service === ProxyServer::INTERNAL_SERVICE ? 'nginx-proxy' : 'nginx';

        return $this->nginxConfigProblem($service, $webserver) === null ? null : $this->lastNginxTestOutput;
    }

    /**
     * Each vhost nginx stops at is repaired once per test: nginx names only the first, and a create and delete of
     * several names a moment apart can leave several. Past this many the render itself is wrong.
     */
    public const MAX_VHOSTS_REPAIRED_PER_TEST = 10;

    /**
     * One domain's vhost decides `nginx -t` for every site on the host: while it names a certificate that is not
     * there yet, or is left broken, every other project's change would be refused. The vhost nginx named in $output is
     * rendered once more from what is stored, which makes a missing certificate again or leaves TLS out, and the test
     * is repeated by the caller. A vhost whose domain is no longer stored is removed instead ({@see removeStrayVhost()}).
     * A domain whose stored settings render the same refused vhost (the change being made) is still refused. The
     * domains in $except are the caller's own render, or ones already repaired, which are not done again.
     *
     * @param  list<string>  $except
     * @return bool whether a vhost was rendered again or removed
     */
    public function renderAgainTheDomainNamedIn(string $output, array $except = []): bool
    {
        $name = self::domainNamedByNginxVerdict($output);
        if ($name === null || in_array($name, $except, true)) {
            return false;
        }

        try {
            $domain = Domain::query()->whereRaw('LOWER(domain) = ?', [$name])->first();
            if ($domain === null) {
                return $this->removeStrayVhost($name);
            }
            $this->renderDomainConfigAgain($domain);
        } catch (\Throwable $e) {
            Log::warning("Could not render the vhost of {$name} again after nginx refused it: ".$e->getMessage());

            return false;
        }
        Log::warning("nginx refused the vhost of {$domain->domain}; it was rendered again from its stored settings and "
            .'the config test repeated.');

        return true;
    }

    /** Only writes: the reload that asked for the test sends it once the config passes. */
    protected function renderDomainConfigAgain(Domain $domain): void
    {
        VhostLock::run(function () use ($domain): void {
            if (! VhostLock::stillStored($domain)) {
                return;
            }
            foreach ($this->domainDrivers($domain) as $driver) {
                $driver->rebuildDomainConfig($domain);
            }
        });
    }

    /**
     * A vhost of a domain that is no longer stored is never rendered again, and while it names the certificate its
     * delete removed, nginx refuses every reload on the host. Its domain is gone, so it goes too. The engine's own
     * files are never one.
     */
    private function removeStrayVhost(string $name): bool
    {
        if (! str_contains($name, '.') || AbstractWebserver::isEngineConfig($name)) {
            return false;
        }
        $this->deleteStrayVhost($name);
        Log::error("nginx refused the vhost of {$name}, a domain that is no longer stored; the vhost was removed and the "
            .'config test repeated.');

        return true;
    }

    /** Only nginx loads it: the vhost goes from each nginx this host renders for. */
    protected function deleteStrayVhost(string $name): void
    {
        foreach ($this->domainDrivers() as $driver) {
            if ($driver instanceof NginxProxy || $driver instanceof Nginx) {
                $driver->deleteDomainConfig($name);
            }
        }
    }

    /**
     * The domain whose vhost or certificate nginx stopped at: `in /etc/nginx/conf.d/<domain>.conf:<line>`, or a
     * certificate of `<project dir>/ssl-certs/<domain>.pem|key` it could not load. Null for anything else.
     */
    public static function domainNamedByNginxVerdict(string $output): ?string
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (! self::isNginxTestVerdict($line)) {
                continue;
            }
            if (preg_match('~cannot load certificate(?: key)? "[^"]*/ssl-certs/([^/"]+)\.(?:pem|key|crt)"~', $line, $m) === 1
                || preg_match('~ in /etc/nginx/conf\.d/([^/\s:]+)\.conf:\d+~', $line, $m) === 1) {
                $name = strtolower($m[1]);

                return filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false ? $name : null;
            }
        }

        return null;
    }

    /** The file in the vhosts directory (`/etc/nginx/conf.d/<file>:<line>`) nginx's verdict stops at, if any. */
    public static function confFileNamedByNginxVerdict(string $output): ?string
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (self::isNginxTestVerdict($line) && preg_match('~ in /etc/nginx/conf\.d/([^/\s:]+):\d+~', $line, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /** `nginx -t` in $service, as webserverConfigProblem() describes. */
    private function nginxConfigProblem(string $service, string $webserver): ?string
    {
        $this->lastNginxTestOutput = '';
        $internal = $service === ProxyServer::INTERNAL_SERVICE;
        $services = Privileged::engineServices($this->system->composeFilePath());
        try {
            $process = $this->system->runProcessOnHost(
                $internal ? $services->proxyNginxConfigTest() : $services->nginxConfigTest(),
                [],
                self::CONFIG_TEST_TIMEOUT
            );
            $output = trim($process->getErrorOutput()."\n".$process->getOutput());
            $this->lastNginxTestOutput = $output;
            $problem = self::configProblemFrom($process->getExitCode(), $output);
        } catch (\Throwable $e) {
            Log::warning('Webserver config test could not be run: '.$e->getMessage());

            return null;
        }

        if ($problem !== null) {
            Log::warning('Webserver config test failed', ['webserver' => $webserver, 'output' => $output]);
        }

        return $problem;
    }

    /**
     * The decision over an `nginx -t` exit code and its output: only nginx's own verdict refuses, never a paused
     * container, a failed exec, a broker that refused, or no output. Testable without a host.
     */
    public static function configProblemFrom(?int $exitCode, string $output): ?string
    {
        if ($exitCode === 0) {
            return null;
        }

        if (! self::isNginxTestVerdict($output)) {
            return null;
        }

        return self::nginxVerdictLine($output);
    }

    private static function isNginxTestVerdict(string $output): bool
    {
        return Str::contains($output, ['[emerg]', 'test failed']);
    }

    /** The line nginx refused on, bounded, so compose warnings cannot push it out. */
    private static function nginxVerdictLine(string $output): string
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (self::isNginxTestVerdict($line)) {
                return Str::limit(trim($line), 200);
            }
        }

        return Str::limit(trim($output), 200);
    }

    /**
     * Asks the broker to reload once this request is answered, detecting the webserver afresh, since a
     * `change-webserver` earlier in this process may have replaced it. A failed detection queues nothing.
     *
     * @param  bool  $rebindIpListeners  nginx only: a delayed host-level container restart, never an init.d one inside
     */
    public function scheduleWebserverReloadInBackground(bool $rebindIpListeners = false): void
    {
        $composeFile = $this->system->composeFilePath();
        $webserver = null;
        try {
            $webserver = $this->detectWebserver();
        } catch (\Exception $e) {
            return;
        }

        $queue = Privileged::webserver()->queueReload($composeFile, $webserver, $rebindIpListeners);
        if ($queue === null) {
            return;
        }

        $this->queueOnHost($queue);
        // Behind an edge server the Docker projects' vhosts live in the internal nginx-proxy, which has to reread them.
        $this->scheduleInternalProxyReloadInBackground();
    }

    /**
     * The internal nginx-proxy's reload, once this request is answered: it is what routes Docker projects while an
     * edge server holds 80/443, and a reload is all it needs (one loopback listener never moves).
     */
    public function scheduleInternalProxyReloadInBackground(): void
    {
        if (! $this->edgeMode()) {
            return;
        }

        $queue = Privileged::webserver()->queueReload(
            $this->system->composeFilePath(),
            'nginx',
            false,
            false,
            true
        );
        if ($queue !== null) {
            $this->queueOnHost($queue);
        }
    }

    /**
     * The reload of whatever serves PHP sites, once this request is answered: the shared PHP server's when there is
     * one (OpenLiteSpeed reads `.htaccess` and a flushed cache only on a reload), else the front's.
     */
    public function schedulePhpServerReloadInBackground(): void
    {
        try {
            $this->detectWebserver();
            $phpServer = $this->phpServer();
        } catch (\Exception $e) {
            return;
        }
        if (! PhpServer::isShared($phpServer)) {
            $this->scheduleWebserverReloadInBackground();

            return;
        }

        $queue = Privileged::webserver()->queueReload($this->system->composeFilePath(), $phpServer, false, true);
        if ($queue !== null) {
            $this->queueOnHost($queue);
        }
    }

    /**
     * Nothing else would say so: a reload the broker could not be asked to run never happens.
     *
     * @param  list<string>  $queue
     */
    private function queueOnHost(array $queue): void
    {
        $process = $this->system->runProcessOnHost($queue);
        if (! $process->isSuccessful()) {
            Log::warning('Could not queue the webserver reload on the host: '
                .Str::limit(trim($process->getErrorOutput().' '.$process->getOutput()), 200));
        }
    }
}
