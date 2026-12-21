<?php

namespace App\System\Services\Webserver;

use App\Exceptions\WebserverNotRunningException;
use App\Jobs\RemoveOpenlitespeedConfigBackups;
use App\Lib\Helpers\Config;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System\Privileged;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Openlitespeed extends AbstractWebserver implements WebserverInterface
{
    use LiteSpeedTrait;

    /** The vhosts the engine writes for itself, never a domain's. */
    private const ENGINE_VHOSTS = ['fallback', 'app-lite-ca', 'app-lite-aa'];

    /** How many times a reload asks whether litespeed runs before it counts it as down; tests shorten the pause between. */
    private const RUNNING_CHECKS = 5;

    /** The edge entry template, read once per driver rather than once per Docker project's vhost. */
    private ?string $edgeEntryTemplate = null;

    public function getDetails(): array
    {
        return [
            'name' => 'OpenLiteSpeed',
            'version' => $this->getVersion(),
            'slug' => $this->getSlug(),
            'metadata' => [
                'web_panel_port' => '7080',
                'web_panel_username' => 'admin',
            ],
        ];
    }

    private function getSlug(): string
    {
        return 'openlitespeed';
    }

    public function addDomain(Domain $domain): void
    {
        $this->rebuildConfig();
    }

    public function rewritesEverySite(): bool
    {
        return true;
    }

    public function deleteDomainConfig(string $domainName): void
    {
        $domains = Domain::getAll();

        $filteredDomains = [];
        foreach ($domains as $domain) {
            if ($domain->domain == $domainName) {
                continue;
            }
            $filteredDomains[] = $domain;
        }

        // The rebuild leaves the name out and prunes its vhost file. A name already gone from the database is rebuilt
        // too while its file is still there, or the file (and the backups beside it) stays on disk for good.
        if (count($domains) != count($filteredDomains) || in_array($domainName.'.conf', $this->filesUnder($this->domainsConfigsDirPath()), true)) {
            $this->rebuildConfig($filteredDomains);
        }
    }

    /**
     * One domain's change: its vhost file is written, the shared config is rendered from the rows and written only when
     * it changed. Every other site's file stays as it is, so a save does not cost a round of broker calls per site on
     * the host; a site whose file is missing is written too, since the config may never name a file that is not there.
     */
    public function rebuildDomainConfig(Domain $domain): void
    {
        $domains = Domain::getAll();
        foreach ($domains as $key => $storedDomain) {
            if ($domain->id == $storedDomain->id) {
                $domains[$key] = $domain;
                break;
            }
        }
        $onDisk = $this->vhostFiles();
        if ($onDisk === null) {
            $this->rebuildConfig($domains);

            return;
        }
        $this->render($domains, $domain, $onDisk);
    }

    /**
     * @param  ?array<Domain>  $domains
     */
    public function rebuildConfig(?array $domains = null): void
    {
        $this->render($domains, null, null);
    }

    /**
     * @param  ?array<Domain>  $domains
     * @param  ?Domain  $changed  the one domain whose vhost file is written, or null to write every site's
     * @param  ?list<string>  $onDisk  the files in the vhosts directory, with $changed
     */
    private function render(?array $domains, ?Domain $changed, ?array $onDisk): void
    {
        $this->forgetCookieIsolationPrepends();
        $currentConfigPath = $this->configPath();
        $currentConfig = $this->system->filesystem()->fileGetContents($currentConfigPath);
        $listenerTemplate = $this->system->filesystem()->fileGetContents($this->system->templatesDirPath().'/listener-openlitespeed.blade.php');
        $virtualHostTemplate = $this->system->filesystem()->fileGetContents($this->system->templatesDirPath().'/virtualHost-openlitespeed.blade.php');
        $virtualHostConfigTemplate = $this->system->filesystem()->fileGetContents($this->system->templatesDirPath().'/virtualHostConfig-openlitespeed.blade.php');

        [$listeners, $allDomains] = $this->listenersByIp(User::getAll(), $domains);
        $listeners = $this->neverWithoutListener($listeners);
        [$otherListenerMaps, $otherListeners, $otherVhosts] = $this->appLiteListeners($onDisk);
        $listenersString = $this->listenersString($listenerTemplate, $listeners, $otherListenerMaps, $otherListeners);
        $virtualHosts = $this->renderedVirtualHosts($allDomains, $virtualHostTemplate, $virtualHostConfigTemplate, $changed, $onDisk);
        $virtualHostsString = $this->virtualHostsString($virtualHosts, $otherVhosts, $onDisk);

        $newConfig = $this->removeBlocks($currentConfig, 'listener');
        $newConfig = $this->removeBlocks($newConfig, 'virtualhost');

        $newConfig = trim($newConfig)."\n\n".trim($listenersString)."\n\n".trim($virtualHostsString);
        $newConfig = $this->withRealIpConfig((string) preg_replace('/\R{3,}/', "\n\n", $newConfig));

        if ($changed === null || trim(self::withoutEdgeProxyProcessor($newConfig)) !== trim(self::withoutEdgeProxyProcessor($currentConfig))) {
            $this->system->filesystem()->filePutContents($currentConfigPath, $newConfig);
        }
        $this->applyEdgeProxyProcessor();
        $this->pruneVirtualHostConfigs($allDomains, $onDisk);
        if ($changed === null) {
            $this->removeConfigBackups();
        }
    }

    /**
     * Each domain's entry in the shared config, its vhost file written on a whole render, and for one domain's change
     * for the domains of that project (a vhost names its project's other names for cookie isolation) and any domain
     * whose file is not there.
     *
     * @param  array<Domain>  $allDomains
     * @param  ?list<string>  $onDisk
     * @return array<string>
     */
    private function renderedVirtualHosts(array $allDomains, string $virtualHostTemplate, string $virtualHostConfigTemplate, ?Domain $changed, ?array $onDisk): array
    {
        $cacheEnabled = empty(Setting::get('disable-lscache'));
        $virtualHosts = [];
        foreach ($allDomains as $domain) {
            $writes = $changed === null || $onDisk === null
                || (string) $domain->domain === (string) $changed->domain
                || (int) $domain->user_id === (int) $changed->user_id
                || ! in_array($domain->domain.'.conf', $onDisk, true);
            $virtualHosts[] = $writes
                ? $this->domainVirtualHost($domain, $cacheEnabled, $virtualHostTemplate, $virtualHostConfigTemplate)
                : $this->virtualHostEntry($domain, $virtualHostTemplate);
        }

        return $virtualHosts;
    }

    /** The shared config without the edge proxy's block, which {@see applyEdgeProxyProcessor()} writes on its own. */
    private static function withoutEdgeProxyProcessor(string $config): string
    {
        return preg_replace('/# panelalpha-edge-proxy-begin.*?# panelalpha-edge-proxy-end\s*/s', '', $config) ?? $config;
    }

    private function configPath(): string
    {
        return $this->system->engineDirPath().'/webserver-config/openlitespeed/httpd_config.conf';
    }

    /**
     * The files in the vhosts directory as root lists them, or null when they cannot be listed.
     *
     * @return ?list<string>
     */
    private function vhostFiles(): ?array
    {
        $process = $this->system->runProcess(Privileged::files()->relativeFilePaths($this->domainsConfigsDirPath()));
        if (! $process->isSuccessful()) {
            return null;
        }
        $files = [];
        foreach (explode("\n", $process->getOutput()) as $path) {
            if ($path !== '' && ! str_contains($path, '/')) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * The vhost file of a name the config no longer registers (a deleted domain, a project moved away) is removed with
     * the copies OpenLiteSpeed keeps beside it; the fallback and the app proxy's own vhosts stay.
     *
     * @param  array<Domain>  $renderedDomains
     * @param  ?list<string>  $onDisk  the vhost files listed before the render, or null to list them now
     */
    private function pruneVirtualHostConfigs(array $renderedDomains, ?array $onDisk = null): void
    {
        $keep = array_fill_keys(self::ENGINE_VHOSTS, true);
        foreach ($renderedDomains as $domain) {
            $keep[(string) $domain->domain] = true;
        }
        $stale = [];
        foreach ($this->vhostNames($onDisk) as $name) {
            if (! isset($keep[$name])) {
                $stale[] = $name;
            }
        }
        if ($stale !== []) {
            $this->removeVirtualHostConfigs($stale);
        }
    }

    /**
     * OpenLiteSpeed keeps a copy of each config file it rewrites (`*.conf0`, `*.conf.txt`, `*.properties0`) in its
     * config and admin directories; the engine writes those files itself, so the copies only pile up.
     */
    public function removeConfigBackups(): void
    {
        $backups = [];
        foreach (['openlitespeed', 'openlitespeed-admin'] as $dir) {
            $root = $this->system->engineDirPath().'/webserver-config/'.$dir;
            foreach ($this->filesUnder($root, 2) as $file) {
                if (preg_match('/\.(conf0|conf\.txt|properties0)$/', $file) === 1) {
                    $backups[] = $root.'/'.$file;
                }
            }
        }
        if ($backups !== []) {
            $this->system->runProcess(Privileged::files()->removeIfExists(...$backups));
        }
    }

    /**
     * OpenLiteSpeed does not always have its copies on disk when lswsctrl returns (they can appear up to 2 s later),
     * so they are looked for once more a little after a restart; a render removes any that are left too.
     */
    private function removeLateConfigBackups(): void
    {
        // A sync queue runs a job at once, which is no later look; the next render removes what is left.
        if (config('queue.default') === 'sync') {
            return;
        }
        try {
            dispatch((new RemoveOpenlitespeedConfigBackups)->delay(now()->addSeconds(RemoveOpenlitespeedConfigBackups::DELAY_SECONDS)));
        } catch (\Throwable) {
            // No queue to take it (an install before the database is up): the next render removes them.
        }
    }

    /**
     * The names with a vhost file, the engine's own (the fallback and the app proxy's) left out.
     *
     * @param  ?list<string>  $files  the vhosts directory's files when they are listed already
     * @return list<string>
     */
    private function vhostNames(?array $files = null): array
    {
        $names = [];
        foreach ($files ?? $this->filesUnder($this->domainsConfigsDirPath()) as $file) {
            if (str_ends_with($file, '.conf')) {
                $names[] = substr($file, 0, -5);
            }
        }

        return $names;
    }

    /** @return array<string> listeners of their own for the app proxy areas on a port other than 80 and 443 */
    private function appLitePortListeners(string $caDomain, string $aaDomain): array
    {
        $otherListeners = [];
        $appLiteCaPort = Config::getIntValue('env.APP_LITE_CA_PORT');
        if (
            $appLiteCaPort
            && ! in_array($appLiteCaPort, [80, 443])
        ) {
            $otherListeners[] = $this->getListenerString('listener-app-lite-ca', (string) $appLiteCaPort, 'app-lite-ca', [$caDomain]);
        }
        $appLiteAaPort = Config::getIntValue('env.APP_LITE_AA_PORT');
        if (
            $appLiteAaPort
            && ! in_array($appLiteAaPort, [80, 443])
        ) {
            $otherListeners[] = $this->getListenerString('listener-app-lite-aa', (string) $appLiteAaPort, 'app-lite-aa', [$aaDomain]);
        }

        return $otherListeners;
    }

    private function domainVirtualHost(Domain $domain, bool $cacheEnabled, string $virtualHostTemplate, string $virtualHostConfigTemplate): string
    {
        if ($this->isEdge() && $domain->getUser()->getTemplate() === 'dind') {
            return $this->edgeDockerVirtualHost($domain);
        }

        $user = $domain->getUser();
        $cacheStorePath = $this->prepareCacheStore($user, $domain, $cacheEnabled);
        $templateVars = $this->domainTemplateVars($domain, $user, $cacheEnabled, $cacheStorePath);
        $virtualHostConfig = Blade::render($virtualHostConfigTemplate, $templateVars);
        $virtualHostConfigPath = $this->system->engineDirPath().'/webserver-config/openlitespeed/vhosts/'.$domain->domain.'.conf';
        $this->system->filesystem()->filePutContents($virtualHostConfigPath, $virtualHostConfig, '994:994');

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/openlitespeed/'.$domain->domain));

        return $this->virtualHostEntry($domain, $virtualHostTemplate);
    }

    /** The domain's entry in the shared config, which names its vhost file; nothing is written. */
    private function virtualHostEntry(Domain $domain, string $virtualHostTemplate): string
    {
        $user = $domain->getUser();
        if ($this->isEdge() && $user->getTemplate() === 'dind') {
            $this->edgeEntryTemplate ??= $this->system->filesystem()->fileGetContents($this->system->templatesDirPath().'/edge/virtualhost-openlitespeed-docker.blade.php');

            return Blade::render($this->edgeEntryTemplate, ['domain' => $domain->domain]);
        }

        return Blade::render($virtualHostTemplate, ['domain' => $domain->domain, 'user' => $user->username]);
    }

    /** @return array<string, mixed> */
    private function domainTemplateVars(Domain $domain, User $user, bool $cacheEnabled, string $cacheStorePath): array
    {
        $connection = $this->projectDomain($domain);
        $project = $connection->project();

        $templateVars = [
            'domain' => $domain->domain,
            'aliases' => $domain->getVhostAltNames(),
            'relative_document_root' => $domain->getDocumentRoot(),
            'user' => $user->username,
            'suspended' => $user->isSuspendedAsStored(),
            'php_port' => $this->phpPortForVersion($domain->getPhpVersion()),
            'lsphp_max_conns' => $user->getLsPhpMaxConns(),
            'cache_enabled' => $cacheEnabled ? '1' : '0',
            'cache_store_path' => $cacheStorePath,
        ];
        $behindFront = $this->behindFront();
        $templateVars['behind_front'] = $behindFront;
        // The front answers ACME challenges and terminates TLS for a site behind it.
        $templateVars = array_merge($templateVars, $behindFront
            ? ['http_acme_challenges_enabled' => false, 'http_acme_challenges_dir' => '']
            : $this->httpAcmeChallengeTemplateVars($domain));
        $templateVars = array_merge($templateVars, $this->siteRedirectTemplateVars($domain, $behindFront));
        $templateVars = array_merge($templateVars, LiteSpeedCookieIsolation::templateVars(CookieScope::forDomain($domain, $user, false), false));
        $templateVars = array_merge($templateVars, $this->cookieIsolationPrependVars($domain, $user));
        if (! $behindFront && $connection->hasServableCertificate()) {
            $templateVars = $this->withServableCertificate($templateVars, $project->projectDirPath().'/ssl-certs', $domain->domain);
        }

        return $templateVars;
    }

    private function fallbackVirtualHost(): string
    {
        $vhRoot = $this->system->engineDirPath().'/webserver-config/document-root';

        return <<<CONFIG
virtualhost fallback {
  vhRoot $vhRoot
  configFile \$SERVER_ROOT/conf/vhosts/fallback.conf
  allowSymbolLink         1
  enableScript            0
  restrained              1
}
CONFIG;
    }

    private function rebuildFallbackVirtualHostConfig(): void
    {
        $docRoot = $this->system->engineDirPath().'/webserver-config/document-root';
        $logDir = $this->system->engineDirPath().'/webserver-logs/openlitespeed/fallback';
        $virtualHostConfig = $this->fallbackVirtualHostConfig($docRoot, $logDir);

        $virtualHostConfigPath = $this->system->engineDirPath().'/webserver-config/openlitespeed/vhosts/fallback.conf';
        $this->system->filesystem()->filePutContents($virtualHostConfigPath, $virtualHostConfig, '994:994');
        $this->system->exec(Privileged::files()->makeDirectories($logDir));
    }

    /**
     * A name no site has: every path is sent to one that does not exist, so the answer is a 404 with the 404 page, not
     * the page itself with a 200 that reads as a site that serves.
     */
    private function fallbackVirtualHostConfig(string $docRoot, string $logDir): string
    {
        return <<<CONFIG
docRoot $docRoot
errorpage 404 {
  url /404.html
}
errorlog $logDir/error.log {
  logLevel                WARNING
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}
accesslog $logDir/access.log {
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}
rewrite  {
  enable                  1
  RewriteCond %{REQUEST_URI} !^/404\.html$
  RewriteRule .* /.panelalpha-no-site [L]
}
CONFIG;
    }

    private function rebuildAppProxyVirtualHostConfig(): void
    {
        $docRoot = $this->system->engineDirPath().'/webserver-config/document-root';
        $appProxyVars = $this->getAppProxyVars();

        $this->writeAppProxyVirtualHostConfig('app-lite-ca', $docRoot, $appProxyVars['ca_proxy_host'], $appProxyVars['ca_proxy_port'], $appProxyVars);
        $this->writeAppProxyVirtualHostConfig('app-lite-aa', $docRoot, $appProxyVars['aa_proxy_host'], $appProxyVars['aa_proxy_port'], $appProxyVars);
    }

    /**
     * @param  array<string>  $domains
     */
    private function getListenerString(string $name, string $port, string $vhost, array $domains): string
    {
        $mapDomains = implode(', ', $domains);
        $cert = $this->getSslCertVars();

        return <<<CONFIG
listener $name {
  address                 *:$port
  secure                  1
  keyFile                 {$cert['ssl_cert_key_file']}
  certFile                {$cert['ssl_cert_file']}
  map $vhost $mapDomains
}
CONFIG;
    }

    private function getVhostString(string $name): string
    {
        $docRoot = $this->system->engineDirPath().'/webserver-config/document-root';

        return <<<CONFIG
virtualhost $name {
  vhRoot $docRoot
  configFile \$SERVER_ROOT/conf/vhosts/$name.conf
  allowSymbolLink         1
  enableScript            0
  restrained              1
}
CONFIG;
    }

    private function getProxyVhostConfigString(string $name, string $docRoot, string $logDir, string $proxyHost, string $proxyPort, string $wsRewriteProxyHost, string $wsRewriteProxyPort): string
    {
        return <<<CONFIG
docRoot $docRoot
errorpage 404 {
  url /404.html
}
errorlog $logDir/error.log {
  logLevel                WARNING
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}
accesslog $logDir/access.log {
  useServer               0
  rollingSize             100M
  keepDays                30
  compressArchive         1
}
extprocessor $name {
  type                    proxy
  address                 http://$proxyHost:$proxyPort
  maxConns                10
  initTimeout             5
  retryTimeout            5
  respBuffer              0
}
context / {
  type                    proxy
  handler                 $name
}
websocket /ws/ {
  address                 $wsRewriteProxyHost:$wsRewriteProxyPort
}
CONFIG;
    }

    private function removeBlocks(string $config, string $blockName): string
    {
        $offset = 0;
        $from = stripos($config, $blockName.' ', $offset);
        while ($from !== false) {
            $to = strpos($config, '}', $from);
            if ($to === false) {
                throw new \Exception("Cannot find closing tag for {$blockName} block");
            }
            $to++;
            if (! Str::contains(substr($config, $from, $to - $from), '{')) {
                $from = stripos($config, $blockName.' ', $to);

                continue;
            }
            $before = substr($config, 0, $from);
            $after = substr($config, $to);
            $config = "{$before}{$after}";
            $offset = $from;
            $from = strpos($config, $blockName.' ', $offset);
        }

        return $config;
    }

    /**
     * The restart is what writes OpenLiteSpeed's config backups (all of them, every time), and they are on disk when
     * lswsctrl returns, so they are removed after it, not only after a render.
     *
     * The reload holds the vhost lock: a render does not write the config halfway through a restart that reads it, and
     * a second restart does not start while litespeed is still coming back from the first.
     *
     * @throws WebserverNotRunningException when litespeed is down after the reload and one start does not bring it back
     */
    public function reload(bool $rebindIpListeners = false): void
    {
        VhostLock::run(function (): void {
            $this->unregisterVirtualHostsWithoutConfig();
            $this->system->runProcess($this->litespeedControl('condrestart'));
            $this->removeConfigBackups();
            $this->removeLateConfigBackups();
            $this->confirmRunning();
        });
    }

    /**
     * `lswsctrl condrestart` does nothing, and exits 0, when litespeed is not running, and a restart that refuses the
     * new config leaves no server at all, so the reload looks at what it left: a server that is down is started once,
     * and one that still is not running fails the reload.
     */
    private function confirmRunning(): void
    {
        $down = $this->litespeedDown();
        if ($down === null) {
            return;
        }
        Log::warning('OpenLiteSpeed was not running after its reload; starting it.', ['status' => $down]);
        $this->system->runProcess($this->litespeedControl('restart'));
        $this->removeConfigBackups();
        $down = $this->litespeedDown();
        if ($down === null) {
            return;
        }
        Log::error('OpenLiteSpeed is not running after its reload and a start: every site it serves is down.', ['status' => $down]);

        throw new WebserverNotRunningException('OpenLiteSpeed', $down);
    }

    /**
     * What `lswsctrl status` says while it says litespeed is not running, asked again for some seconds first (a restart
     * says so for a moment before the new server writes its pid file); null when it runs, and when it cannot be asked
     * (a container that is not up), which tells nothing about litespeed.
     */
    private function litespeedDown(): ?string
    {
        $pause = (int) config('webserver.litespeed_status_pause_ms', 2000);
        for ($check = 1; ; $check++) {
            $process = $this->system->runProcess($this->litespeedControl('status'));
            if (! $process->isSuccessful()) {
                Log::warning('Could not ask OpenLiteSpeed whether it runs after its reload.', ['error' => trim($process->getErrorOutput() ?: $process->getOutput())]);

                return null;
            }
            $status = trim($process->getOutput());
            if (! str_contains($status, 'litespeed is not running')) {
                return null;
            }
            if ($check >= self::RUNNING_CHECKS) {
                return $status;
            }
            usleep($pause * 1000);
        }
    }

    /**
     * A vhost the shared config names without its file stops OpenLiteSpeed for every site on the next restart ("Path
     * for vhost config is invalid"), and the old server has already stopped by then. Such a name is taken out of the
     * config before the restart, whatever left it there.
     */
    private function unregisterVirtualHostsWithoutConfig(): void
    {
        $config = $this->system->filesystem()->cat($this->configPath());
        if ($config === null) {
            return;
        }
        $named = self::virtualHostConfigFiles($config);
        if ($named === []) {
            return;
        }
        $onDisk = $this->vhostFiles();
        if ($onDisk === null) {
            return;
        }
        $missing = array_keys(array_diff($named, $onDisk));
        if ($missing === []) {
            return;
        }
        Log::warning('The OpenLiteSpeed config named vhosts whose file is gone; they are left out of it before the restart.', ['vhosts' => $missing]);
        $this->system->filesystem()->filePutContents($this->configPath(), self::withoutVirtualHosts($config, $missing));
    }

    /**
     * The vhost file each virtualhost of the config names in the vhosts directory, by vhost name; a vhost configured
     * inline or elsewhere is not listed.
     *
     * @return array<string, string>
     */
    public static function virtualHostConfigFiles(string $config): array
    {
        preg_match_all('/^[ \t]*virtualhost[ \t]+(\S+)[ \t]*\{(.*?)^[ \t]*\}/ms', $config, $blocks, PREG_SET_ORDER);
        $files = [];
        foreach ($blocks as [, $name, $body]) {
            if (preg_match('#^[ \t]*configFile[ \t]+\$SERVER_ROOT/conf/vhosts/([^/\s]+)[ \t]*$#m', $body, $file) === 1) {
                $files[$name] = $file[1];
            }
        }

        return $files;
    }

    /**
     * The config without the named vhosts and the listener maps that send names to them.
     *
     * @param  list<string>  $names
     */
    public static function withoutVirtualHosts(string $config, array $names): string
    {
        foreach ($names as $name) {
            $quoted = preg_quote($name, '/');
            $config = preg_replace('/^[ \t]*virtualhost[ \t]+'.$quoted.'[ \t]*\{.*?^[ \t]*\}[ \t]*\R?/ms', '', $config) ?? $config;
            $config = preg_replace('/^[ \t]*map[ \t]+'.$quoted.'[ \t].*\R?/m', '', $config) ?? $config;
        }

        return $config;
    }

    public function restart(): void
    {
        $this->system->runProcess($this->litespeedControl('fullrestart'));
        $this->removeConfigBackups();
        $this->removeLateConfigBackups();
    }

    /** The domains with a vhost, read as root; the fallback and the app proxy's vhosts are not domains to clean up. */
    public function listDomains(): array
    {
        return array_values(array_filter($this->vhostNames(), static fn (string $name): bool => ! in_array($name, self::ENGINE_VHOSTS, true)));
    }

    /**
     * The shared config stops naming the vhosts before their files go, in one change under the vhost lock: a restart in
     * between would read a vhost without its file and stop the server for every site on the host. A webserver never set
     * up here has no config, and only its files are removed.
     */
    public function deleteDomainsConfigs(array $domainNames): void
    {
        VhostLock::run(function () use ($domainNames): void {
            $config = $domainNames === [] ? null : $this->system->filesystem()->cat($this->configPath());
            if ($config !== null) {
                $newConfig = self::withoutVirtualHosts($config, array_values($domainNames));
                if ($newConfig !== $config) {
                    $this->system->filesystem()->filePutContents($this->configPath(), $newConfig);
                }
            }
            $this->removeVirtualHostConfigs($domainNames);
        });
    }

    /**
     * The glob stays a glob; the name is a positional argument, never shell.
     *
     * @param  array<string>  $domainNames
     */
    private function removeVirtualHostConfigs(array $domainNames): void
    {
        $dir = $this->system->engineDirPath().'/webserver-config/openlitespeed/vhosts';
        foreach ($domainNames as $domainName) {
            $configFile = $dir.'/'.$domainName.'.conf';
            $this->system->exec(Privileged::scripts()->removeStartingWith($configFile));
        }
    }

    /** OpenLiteSpeed has no serial number, so the LiteSpeed serial write it would inherit is refused. */
    public function updateConfig(string $name, string $value): void
    {
        if ($name === 'serial_number') {
            throw new \Exception('OpenLiteSpeed has no serial number to update');
        }

        parent::updateConfig($name, $value);
    }

    public function toggleModsecurity(): void
    {
        $config = Setting::getModsecConfig();

        $currentConfigPath = $this->system->engineDirPath().'/webserver-config/openlitespeed/httpd_config.conf';
        $currentConfig = $this->system->filesystem()->fileGetContents($currentConfigPath);

        $blockExists = stripos($currentConfig, 'module mod_security') !== false;

        if ($config['mode'] === 'off' && ! $blockExists) {
            return;
        }

        $newConfig = $this->removeBlocks($currentConfig, 'module mod_security');

        if ($config['mode'] === 'off') {
            $this->system->filesystem()->filePutContents($currentConfigPath, $newConfig);
            $this->restartForModsecurity();

            return;
        }

        $modsecString = "module mod_security {\n";
        $modsecString .= "  modsecurity on\n";
        $modsecString .= "  modsecurity_rules_file /opt/modsecurity/main.conf\n";
        $modsecString .= "}\n";

        $newConfig = trim($newConfig)."\n\n".$modsecString;
        $this->system->filesystem()->filePutContents($currentConfigPath, $newConfig);
        $this->restartForModsecurity();
    }

    public function toggleLscache(): void
    {
        $disabled = ! empty(Setting::get('disable-lscache'));
        $cacheStorePath = $this->system->engineDirPath().'/data/lscache';
        $cacheLsEnabled = $disabled ? '0' : '1';
        $this->system->runProcess(Privileged::files()->makeDirectories($cacheStorePath));
        $this->system->runProcess(Privileged::files()->changeOwnerRecursively('nobody:www-data', $cacheStorePath));

        $currentConfigPath = $this->system->engineDirPath().'/webserver-config/openlitespeed/httpd_config.conf';
        $currentConfig = $this->system->filesystem()->fileGetContents($currentConfigPath);

        $blockExists = stripos($currentConfig, 'module cache') !== false;
        if ($disabled && ! $blockExists) {
            return;
        }

        $newConfig = $this->removeBlocks($currentConfig, 'module cache');
        if ($disabled) {
            $this->system->filesystem()->filePutContents($currentConfigPath, $newConfig);
            $this->reload();

            return;
        }

        $configString = $this->cacheModuleBlock($cacheStorePath, $cacheLsEnabled);

        $newConfig = trim($newConfig)."\n\n".$configString;
        $this->system->filesystem()->filePutContents($currentConfigPath, $newConfig);
        $this->rebuildConfig();
        $this->reload();
    }

    private function cacheModuleBlock(string $cacheStorePath, string $cacheLsEnabled): string
    {
        $configString = '';
        $configString .= "module cache {\n";
        $configString .= "  internal 1\n";
        $configString .= "  checkPrivateCache 1\n";
        $configString .= "  checkPublicCache 1\n";
        $configString .= "  maxCacheObjSize 10000000\n";
        $configString .= "  maxStaleAge 200\n";
        $configString .= "  qsCache 1\n";
        $configString .= "  reqCookieCache 1\n";
        $configString .= "  respCookieCache 1\n";
        $configString .= "  ignoreReqCacheCtrl \n";
        $configString .= "  ignoreRespCacheCtrl \n";
        $configString .= "  enableCache 0\n";
        $configString .= "  expireInSeconds 43200\n";
        $configString .= "  enablePrivateCache \n";
        $configString .= "  privateExpireInSeconds \n";
        $configString .= "  storagePath {$cacheStorePath}\n";
        $configString .= "  ls_enabled {$cacheLsEnabled}\n";
        $configString .= "}\n";

        return $configString;
    }
}
