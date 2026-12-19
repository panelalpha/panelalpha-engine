<?php

namespace App\System\Services\Webserver;

use App\Exceptions\WebserverConfigRejectedException;
use App\Lib\Domains\MainDomainRename;
use App\Lib\Domains\RedirectTarget;
use App\Lib\Helpers\Config;
use App\Models\Domain;
use App\Models\User;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Project\Domain as ProjectDomain;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

abstract class AbstractWebserver implements WebserverInterface
{
    protected EngineSystem $system;

    private bool $behindFront = false;

    /** Whether this driver is the edge server on 80/443, which also forwards Docker projects and the panel inward. */
    private bool $edge = false;

    private bool $restartsOnceAnswered = false;

    private ?NginxConfigInstall $nginxConfigInstall = null;

    public function __construct(EngineSystem $system)
    {
        $this->system = $system;
    }

    protected function projectDomain(Domain $domain): ProjectDomain
    {
        return $this->system->project($domain->getUser())->domain($domain);
    }

    protected function phpPortForVersion(?string $phpVersion): int
    {
        if (! $phpVersion || ! Str::contains($phpVersion, '.')) {
            return 9083;
        }

        [$major, $minor] = explode('.', $phpVersion);

        return (int) "90{$major}{$minor}";
    }

    /**
     * @return array{
     *   name: string,
     *   version: ?string,
     *   slug: string,
     *   metadata: array,
     * }
     */
    public function getDetails(): array
    {
        return [
            'name' => 'Unknown',
            'version' => null,
            'slug' => 'unknown',
            'metadata' => [],
        ];
    }

    /**
     * The catch-all's route to the panel. It answers the host's addresses and the names in `fallback_proxy_names`
     * ({@see PanelHostNames}); every other name it gets is one no site claims any more, and answers 404. The names in
     * `fallback_redirect_names` send the visitor to the panel's own URL, `fallback_redirect_url`, instead.
     *
     * @return array<string, mixed>
     */
    protected function getFallbackVars(): array
    {
        $default = [
            'fallback_proxy' => false,
            'fallback_proxy_host' => 'localhost',
            'fallback_proxy_port' => 8080,
            'fallback_proxy_names' => [],
            'fallback_redirect_names' => [],
            'fallback_redirect_url' => null,
        ];

        if (! config('env.APP_LITE_PROXY_ENABLED')) {
            return $default;
        }

        if (config('env.APP_LITE_CA_PORT') || config('env.APP_LITE_CA_DOMAIN')) {
            return $default;
        }

        $names = PanelHostNames::current();
        $panelUrl = PanelHostNames::panelUrl();
        $redirected = PanelHostNames::redirected($names, $panelUrl);

        return [
            'fallback_proxy' => true,
            'fallback_proxy_host' => config('env.APP_LITE_PROXY_CA_HOST'),
            'fallback_proxy_port' => config('env.APP_LITE_PROXY_CA_PORT'),
            'fallback_proxy_names' => $names,
            'fallback_redirect_names' => $redirected,
            'fallback_redirect_url' => $redirected === [] ? null : rtrim((string) $panelUrl, '/'),
        ];
    }

    /** @return array{ssl_cert_file: string, ssl_cert_key_file: string} */
    protected function getSslCertVars(): array
    {
        return $this->defaultServerCertificate()->templateVars();
    }

    protected function defaultServerCertificate(): DefaultServerCertificate
    {
        return new DefaultServerCertificate($this->system);
    }

    /**
     * @return array{http_acme_challenges_enabled: bool, http_acme_challenges_dir: string}
     */
    protected function httpAcmeChallengeTemplateVars(Domain $domain): array
    {
        $dir = $this->system->engineDirPath().'/data/webserver/acme-challenges/'.$domain->domain;

        return [
            'http_acme_challenges_enabled' => $this->httpAcmeChallengesEnabled($dir),
            'http_acme_challenges_dir' => $dir,
        ];
    }

    private function httpAcmeChallengesEnabled(string $dir): bool
    {
        $fs = $this->system->filesystem();
        if (! $fs->directoryExists($dir)) {
            return false;
        }

        $process = $this->system->runProcess(Privileged::files()->listAllNames($dir));
        if ($process->getExitCode() !== 0) {
            return false;
        }

        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $name) {
            if ($name !== '' && $name !== '.' && $name !== '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string,string>
     */
    protected function getAppProxyVars(): array
    {
        return [...self::clientAreaProxyVars(), ...self::adminAreaProxyVars(), ...self::websocketProxyVars()];
    }

    /**
     * @return array<string,string>
     */
    private static function clientAreaProxyVars(): array
    {
        $caPort = Config::getIntValue('env.APP_LITE_CA_PORT');
        $caServerName = '_';
        $caDomain = Config::getStringValue('env.APP_LITE_CA_DOMAIN');
        if (! empty($caDomain)) {
            $caServerName = $caDomain;
        }
        $caEnabled = $caPort || $caDomain;
        $caProxyHost = Config::getStringValue('env.APP_LITE_PROXY_CA_HOST');
        $caProxyPort = Config::getIntValue('env.APP_LITE_PROXY_CA_PORT');

        return [
            'client_area' => (string) $caEnabled,
            'ca_port' => (string) $caPort,
            'ca_server_name' => $caServerName,
            'ca_proxy_host' => (string) $caProxyHost,
            'ca_proxy_port' => (string) $caProxyPort,
        ];
    }

    /**
     * @return array<string,string>
     */
    private static function adminAreaProxyVars(): array
    {
        $aaPort = Config::getIntValue('env.APP_LITE_AA_PORT');
        $aaServerName = '_';
        $aaDomain = Config::getStringValue('env.APP_LITE_AA_DOMAIN');
        if (! empty($aaDomain)) {
            $aaServerName = $aaDomain;
        }
        $aaEnabled = $aaPort || $aaDomain;

        return [
            'admin_area' => (string) $aaEnabled,
            'aa_port' => (string) $aaPort,
            'aa_server_name' => $aaServerName,
            'aa_proxy_host' => (string) Config::getStringValue('env.APP_LITE_PROXY_AA_HOST'),
            'aa_proxy_port' => (string) Config::getIntValue('env.APP_LITE_PROXY_AA_PORT'),
        ];
    }

    /**
     * @return array<string,string>
     */
    private static function websocketProxyVars(): array
    {
        return [
            'ws_proxy_host' => (string) Config::getStringValue('env.APP_LITE_PROXY_WS_HOST'),
            'ws_proxy_port' => (string) Config::getIntValue('env.APP_LITE_PROXY_WS_PORT'),
            'ws_rewrite_proxy_host' => (string) Config::getStringValue('env.APP_LITE_PROXY_WS_REWRITE_HOST'),
            'ws_rewrite_proxy_port' => (string) Config::getIntValue('env.APP_LITE_PROXY_WS_REWRITE_PORT'),
        ];
    }

    /**
     * The addresses every generated config listens on, seeded with the engine's own so a fresh install never
     * listens on a wildcard: nginx cannot rebind from one to an address on reload, and every vhost stays unloaded.
     */
    public function getAllIpsVars(): array
    {
        $defaults = User::defaultBindIpAddresses();
        $ipsv4 = $defaults['ipv4'];
        $ipsv6 = $defaults['ipv6'];
        foreach (User::getAll() as $user) {
            $userIps = $user->getBindIpAddresses();
            $ipsv4 = [...$ipsv4, ...$userIps['ipv4']];
            $ipsv6 = [...$ipsv6, ...$userIps['ipv6']];
        }
        $ipsv4 = array_unique($ipsv4);
        $ipsv6 = array_unique($ipsv6);
        $vars = [
            'ips_v4' => $ipsv4,
            'ips_v6' => $ipsv6,
        ];

        return $vars;
    }

    public function resetWebPanelPassword(): string
    {
        throw new \Exception('Operation not supported on current webserver');
    }

    public function updateConfig(string $name, string $value): void
    {
        throw new \Exception('Unsupported config entry for current webserver');
    }

    /**
     * $command is a shell line for sites-http's own shell, never the host's.
     *
     * The test and the reload hold the vhost lock: `nginx -t` loads every site's vhost and certificate, and another
     * project's change writes its vhost before the certificate it names, so a test in between would refuse this
     * change for that project's half-written files.
     *
     * @throws WebserverConfigRejectedException when nginx refuses the rendered config
     */
    protected function reloadNginx(): void
    {
        VhostLock::run(function (): void {
            $this->system->webserver()->assertNginxConfigAccepted();
            $this->system->exec(Privileged::engineServices($this->system->composeFilePath())->nginxReload());
        });
    }

    /** This driver's own logs, which for the shared PHP server behind the front is not the front's. */
    public function logsDirPath(): string
    {
        return $this->system->engineDirPath().'/webserver-logs/'.$this->slug();
    }

    public function domainsConfigsDirPath(): string
    {
        return $this->system->engineDirPath().'/webserver-config/'.$this->slug().'/vhosts';
    }

    /**
     * The files under $dir, relative to it, as root reads them through the broker. The engine runs as www-data, and a
     * webserver may keep its config where www-data cannot read (OpenLiteSpeed's is 0750 lsadm), where a glob finds
     * nothing and silently skips every cleanup.
     *
     * @param  int  $maxDepth  how many directories down a file may be; 0 is $dir itself
     * @return list<string> none when $dir is missing
     */
    protected function filesUnder(string $dir, int $maxDepth = 0): array
    {
        $process = $this->system->runProcess(Privileged::files()->relativeFilePaths($dir));
        if (! $process->isSuccessful()) {
            return [];
        }
        $files = [];
        foreach (explode("\n", $process->getOutput()) as $path) {
            if ($path !== '' && substr_count($path, '/') <= $maxDepth) {
                $files[] = $path;
            }
        }
        sort($files);

        return $files;
    }

    /** The webserver this driver renders for; a driver of no known class renders for the front. */
    public function slug(): string
    {
        return match (true) {
            $this instanceof NginxProxy => 'nginx-proxy',
            $this instanceof Nginx => 'nginx',
            $this instanceof Apache => 'apache',
            $this instanceof Openlitespeed => 'openlitespeed',
            $this instanceof Litespeed => 'litespeed',
            default => $this->system->webserver()->getCurrentWebserver(),
        };
    }

    /**
     * Renders and reloads this webserver as the shared PHP server behind nginx-proxy (`sites-backend`) rather than as
     * the front: it then listens only on 127.0.0.1:8098, without TLS, app-lite, ACME or ModSecurity, all of which the
     * front does. Only `Webserver::phpServerDriver()` places a driver so.
     */
    public function placeBehindFront(): static
    {
        $this->behindFront = $this->slug() !== 'nginx-proxy';

        return $this;
    }

    protected function behindFront(): bool
    {
        return $this->behindFront;
    }

    /**
     * How this driver puts a file into nginx's vhosts directory: tested by the nginx that loads it, and only left
     * there when that nginx accepts it ({@see NginxConfigInstall}).
     */
    protected function nginxConfig(): NginxConfigInstall
    {
        return $this->nginxConfigInstall ??= new NginxConfigInstall($this->system, fn (): ?string => $this->nginxTestService());
    }

    /**
     * The compose service whose nginx loads this driver's vhosts directory right now, so `nginx -t` there tests them;
     * null when no running nginx does (another webserver is the front, or this one is not started yet), and its files
     * are then written untested, to be read when it starts.
     */
    protected function nginxTestService(): ?string
    {
        return null;
    }

    /** Whether the front running now is this driver's webserver; false when that cannot be told. */
    protected function runsAsFront(): bool
    {
        try {
            return $this->system->webserver()->getCurrentWebserver() === $this->slug();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Marks this driver as the edge server: the front on 80/443, serving the PHP sites itself and forwarding one
     * generic vhost per Docker project, and one for the bare host IP, to the internal nginx-proxy on
     * 127.0.0.1:8099. Only `Webserver::driver()` places a driver so.
     */
    public function edge(bool $edge = true): static
    {
        $this->edge = $edge && $this->slug() !== 'nginx-proxy';

        return $this;
    }

    protected function isEdge(): bool
    {
        return $this->edge;
    }

    /**
     * A PHP site's own redirects, for a server that answers the visitor itself (an edge server, or one with no front):
     * Force HTTPS on :80 and the domain's redirect URL on both ports, as nginx-proxy renders them. A server behind the
     * front gets neither: the front has redirected before a request reaches it, and every request it sees is plain
     * HTTP, so a Force HTTPS there would loop.
     *
     * @return array{force_https_redirect: bool, redirect_url: ?string}
     */
    protected function siteRedirectTemplateVars(Domain $domain, bool $behindFront): array
    {
        if ($behindFront) {
            return ['force_https_redirect' => false, 'redirect_url' => null];
        }

        return [
            'force_https_redirect' => $domain->forceHttpsRedirectEnabled(),
            'redirect_url' => self::renderableRedirectUrl($domain->getRedirectUrl()),
        ];
    }

    /**
     * A redirect URL fit to be written into any server's config: one with whitespace, quotes or a character the
     * configs give a meaning to ($, ;, braces, backticks, a backslash, angle brackets) is left out and logged, as
     * nginx-proxy does.
     */
    protected static function renderableRedirectUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (preg_match('/[\s"\'\\\\$;{}`<>]/', $url) === 1) {
            Log::warning('Refusing to render a redirect URL with config metacharacters for a domain; clear or re-enter it in the panel.');

            return null;
        }

        return RedirectTarget::ascii($url);
    }

    /**
     * What an edge server forwards a Docker project's requests to: the internal nginx-proxy, which routes them by
     * Host to the project's own container port (proxy rules, zero-downtime RouteSwitch).
     *
     * @return array{edge_proxy_host: string, edge_proxy_port: int}
     */
    protected function edgeProxyVars(): array
    {
        return ['edge_proxy_host' => ProxyServer::INTERNAL_HOST, 'edge_proxy_port' => ProxyServer::INTERNAL_PORT];
    }

    /**
     * The variables an edge server's vhost needs for a Docker project: the domain, its names, and TLS with the
     * certificate the engine already holds for it (nginx-proxy's own files, so a switch keeps it).
     *
     * @return array<string, mixed>
     */
    protected function edgeDockerTemplateVars(Domain $domain): array
    {
        $user = $domain->getUser();
        $connection = $this->projectDomain($domain);
        $ips = $user->getBindIpAddresses();
        $certDir = $connection->project()->projectDirPath().'/ssl-certs';

        $vars = [
            'domain' => $domain->domain,
            'aliases' => $domain->getVhostAltNames(),
            'user' => $user->username,
            'suspended' => $user->status === 'suspended',
            'ips_v4' => $ips['ipv4'],
            'ips_v6' => $ips['ipv6'],
            'ssl_enabled' => false,
            // As nginx-proxy: :80 redirects only when the domain asks for it, and otherwise serves the app over HTTP.
            'force_https_redirect' => $domain->forceHttpsRedirectEnabled(),
            'ssl_cert_pem_file' => "{$certDir}/{$domain->domain}.pem",
            'ssl_cert_file' => "{$certDir}/{$domain->domain}.crt",
            'ssl_cert_key_file' => "{$certDir}/{$domain->domain}.key",
            'ssl_cert_ca_file' => "{$certDir}/{$domain->domain}.ca",
            ...$this->httpAcmeChallengeTemplateVars($domain),
            ...$this->edgeProxyVars(),
        ];
        if ($this->edgeHasCertificate($connection)) {
            $vars['ssl_enabled'] = true;
        }

        return $vars;
    }

    /**
     * Whether the certificate this driver's TLS block loads exists: nginx and the LiteSpeed pair read `.pem` and
     * `.key`, Apache `.crt`. A vhost naming a missing file fails the config test of every site on the host.
     */
    protected function edgeHasCertificate(ProjectDomain $connection): bool
    {
        return $connection->hasServableCertificate();
    }

    /**
     * The edge server's catch-all vhost for the bare host IP: the panel, and anything else no site claims, forwarded
     * to the internal nginx-proxy exactly as nginx-proxy's own default server would have answered it.
     *
     * @return array<string, mixed>
     */
    protected function edgePanelTemplateVars(): array
    {
        $ips = $this->getAllIpsVars();

        return [
            'ips_v4' => $ips['ips_v4'],
            'ips_v6' => $ips['ips_v6'],
            ...$this->getSslCertVars(),
            ...$this->edgeProxyVars(),
        ];
    }

    /**
     * The template variables that place a site or default server: the account's addresses on 80 at the front,
     * 127.0.0.1:8098 behind it.
     *
     * @param  array{ipv4: array<string>, ipv6: array<string>}  $ips
     * @return array{ips_v4: array<string>, ips_v6: array<string>, http_port: int, behind_front: bool}
     */
    protected function listenVars(array $ips): array
    {
        if ($this->behindFront()) {
            return ['ips_v4' => [PhpServer::LISTEN_HOST], 'ips_v6' => [], 'http_port' => PhpServer::LISTEN_PORT, 'behind_front' => true];
        }

        return ['ips_v4' => $ips['ipv4'], 'ips_v6' => $ips['ipv6'], 'http_port' => 80, 'behind_front' => false];
    }

    public function rebuildDomainConfig(Domain $domain): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    /**
     * @param  ?array<Domain>  $domains
     */
    public function rebuildConfig(?array $domains = null): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    /**
     * The whole config, for a driver that does not tell the vhosts apart from the rest ({@see NginxProxy} does).
     *
     * @param  ?array<Domain>  $domains
     */
    public function rebuildAfterDomainsRemoved(?array $domains = null): void
    {
        $this->rebuildConfig($domains);
    }

    /**
     * Whether new address-specific listen directives need a container restart rather than a graceful reload;
     * only the nginx variants override this.
     */
    public function needsIpListenerRebind(): bool
    {
        return false;
    }

    public function reload(bool $rebindIpListeners = false): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    /**
     * For webservers whose reload never restarts them; nginx-proxy's can, so it overrides this.
     */
    public function reloadRouting(): void
    {
        $this->reload(false);
    }

    public function restart(): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    /**
     * Its ModSecurity restart waits until the current request is answered. The front carries the panel too, and a
     * panel request still open when the front restarts is cut, or held until the container is killed.
     */
    public function restartingOnceAnswered(): static
    {
        $this->restartsOnceAnswered = true;

        return $this;
    }

    /** {@see restart()} now, or after the answer when {@see restartingOnceAnswered()} asked for it; a failure then is only logged. */
    protected function restartForModsecurity(): void
    {
        if (! $this->restartsOnceAnswered) {
            $this->restart();

            return;
        }
        app()->terminating(function (): void {
            try {
                $this->restart();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    public function addDomain(Domain $domain): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    /**
     * Whether adding or deleting one name rewrites every site's configuration from the saved rows: the (Open)LiteSpeed
     * pair do, one file for the whole host, and each rewrite is followed by a restart. A main domain rename renders
     * the host once, after its rows are swapped, so the calls before that pass no render to them
     * ({@see MainDomainRename}).
     */
    public function rewritesEverySite(): bool
    {
        return false;
    }

    /**
     * Every webserver writes one vhost per domain, each its own way; declared here because
     * {@see rebuildDomainConfigs()} calls it.
     */
    public function createDomainConfig(Domain $domain): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    /**
     * Write the vhost for every domain, defaulting to all of them: the tail every rebuildConfig() shares except
     * the LiteSpeed pair's, which regenerate one whole config file. Each domain's project is read again under the lock:
     * a maintenance change stores its state under it, and a project read before that would be rendered back without
     * the change.
     *
     * @param  ?array<Domain>  $domains
     */
    protected function rebuildDomainConfigs(?array $domains = null): void
    {
        foreach ($domains ?? Domain::getAll() as $domain) {
            // Each domain under the lock, after the others' changes: one removed meanwhile is not written back, and
            // neither is one whose account another project's delete has taken (its user is gone before its domains),
            // which would otherwise fail this whole rebuild, and the task that asked for it, on that account.
            VhostLock::run(function () use ($domain): void {
                $domain->unsetRelation('user');
                if (VhostLock::stillStored($domain) && self::hasAccount($domain) && $this->rendersDomain($domain)) {
                    $this->createDomainConfig($domain);
                }
            });
        }

        $this->pruneDomainConfigs($this->behindFront() ? $this->renderedDomainNames() : null);
    }

    /**
     * Behind the proxy server, only the PHP hosting sites it routes here: a Docker or git project never reaches this
     * webserver, so it gets no vhost, and one left from before is pruned.
     */
    public function rendersDomain(Domain $domain): bool
    {
        return ! $this->behindFront() || PhpServer::servesUser($domain->getUser());
    }

    /**
     * Whether the domain's account is still stored: a project being deleted loses its user row while its domains
     * are still listed, and {@see Domain::getUser()} throws for them.
     */
    protected static function hasAccount(Domain $domain): bool
    {
        return User::query()->whereKey($domain->user_id)->exists();
    }

    /** @return list<string> */
    private function renderedDomainNames(): array
    {
        $names = [];
        foreach (Domain::getAll() as $domain) {
            if (self::hasAccount($domain) && $this->rendersDomain($domain)) {
                $names[] = (string) $domain->domain;
            }
        }

        return $names;
    }

    /**
     * Remove per-domain vhosts whose domain is not in the database; `$liveDomains` stands in for
     * `Domain::getAll()` so the rule can be tested without one.
     *
     * @param  ?list<string>  $liveDomains  the domains still in the database
     * @return list<string> the domain names pruned
     */
    public function pruneDomainConfigs(?array $liveDomains = null): array
    {
        $dir = $this->domainsConfigsDirPath();
        if (! is_dir($dir)) {
            return [];
        }

        $known = self::knownDomains($liveDomains);
        $pruned = [];
        foreach (glob($dir.'/*.conf') ?: [] as $file) {
            $name = basename($file, '.conf');
            if (self::isEngineConfig($name)) {
                continue;
            }
            if (! isset($known[$name])) {
                $this->deleteDomainConfig($name);
                $pruned[] = $name;
            }
        }

        return $pruned;
    }

    /**
     * @param  ?list<string>  $liveDomains
     * @return array<string, true>
     */
    private static function knownDomains(?array $liveDomains): array
    {
        $known = [];
        foreach ($liveDomains ?? array_map(
            static fn (Domain $d): string => (string) $d->domain,
            Domain::getAll()
        ) as $name) {
            $known[(string) $name] = true;
        }

        return $known;
    }

    /** The files the engine keeps beside the domains' vhosts, which no domain row stands for. */
    public static function isEngineConfig(string $name): bool
    {
        return $name === '' || $name === 'app-lite' || str_starts_with($name, 'proxy-rule-')
            || $name === 'stream' || $name === 'nginx';
    }

    /**
     * @return array<string>
     */
    public function listDomains(): array
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    public function deleteDomainConfig(string $domainName): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    public function deleteDomainsConfigs(array $domainNames): void
    {
        throw new \Exception('Method '.__METHOD__.' not implemented for class '.get_called_class());
    }

    public function deleteDomainLogsDir(string $domainName): void
    {
        if (! self::isOneDomainName($domainName)) {
            Log::warning('Not removing the webserver logs of a domain named '.json_encode($domainName).': it is no single folder name.');

            return;
        }
        $slug = $this->getDetails()['slug'];
        $dir = $this->system->engineDirPath()."/webserver-logs/{$slug}";
        $this->system->runProcess(Privileged::files()->removeTree("{$dir}/{$domainName}"));
    }

    /** A blank or path-like name would make the tree the logs folder of every domain, or one outside it. */
    private static function isOneDomainName(string $name): bool
    {
        return trim($name) !== '' && $name !== '.' && $name !== '..' && strpbrk($name, "/\\\0") === false;
    }

    public function deleteDomainsLogsDirs(array $domainNames): void
    {
        foreach ($domainNames as $domainName) {
            $this->deleteDomainLogsDir($domainName);
        }
    }

    public function toggleModsecurity(): void {}

    public function toggleLscache(): void {}
}
