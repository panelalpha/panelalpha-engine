<?php

namespace App\System\Services\Webserver;

use App\Exceptions\DockerErrorException;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System\Privileged;
use App\System\Privileged\RootEngineServices;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait LiteSpeedTrait
{
    /** @var array<string, ?string> the PHP path of each account's cookie isolation prepend this render wrote, or null */
    private array $cookieIsolationPrepends = [];

    private function forgetCookieIsolationPrepends(): void
    {
        $this->cookieIsolationPrepends = [];
    }

    /**
     * @return array{cookie_isolation_php_prepend: ?string}
     */
    private function cookieIsolationPrependVars(Domain $domain, User $user): array
    {
        if (! array_key_exists($user->username, $this->cookieIsolationPrepends)) {
            $this->cookieIsolationPrepends[$user->username] = $this->writeCookieIsolationPrepend($user);
        }
        $prepend = $this->cookieIsolationPrepends[$user->username];

        return LiteSpeedPhpCookieIsolation::templateVars($prepend !== null && $this->phpMayOpen($domain, $user, $prepend) ? $prepend : null);
    }

    /** The account's prepend, rewritten from its current names; null where there is nothing to isolate or no home. */
    public function writeCookieIsolationPrepend(User $user): ?string
    {
        if ($user->getTemplate() === 'dind') {
            return null;
        }
        $scope = CookieScope::forAccount($user);
        if (! LiteSpeedPhpCookieIsolation::isNeeded($scope)) {
            return null;
        }
        $home = rtrim($this->system->homesDirPath(), '/').'/'.$user->username;
        try {
            if (! $this->system->filesystem()->isDir($home)) {
                return null;
            }
            $this->system->filesystem()->writeFileReplacingPath(
                LiteSpeedPhpCookieIsolation::path($this->system->homesDirPath(), $user->username),
                LiteSpeedPhpCookieIsolation::prepend($scope),
                null,
                '0644',
            );
        } catch (\Throwable $e) {
            Log::warning('Cookie isolation prepend not written; the account\'s PHP runs without it', [
                'username' => $user->username,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return LiteSpeedPhpCookieIsolation::path(LiteSpeedPhpCookieIsolation::PHP_HOMES_DIR, $user->username);
    }

    /**
     * A prepend open_basedir keeps PHP from opening stops every request with a fatal error, so it is not named there.
     * The domain's own .user.ini decides over the version's custom.ini, as PHP reads them; a .htaccess php_value has to
     * allow it as well.
     */
    private function phpMayOpen(Domain $domain, User $user, string $prepend): bool
    {
        try {
            $php = $this->system->project($user)->php();
            $version = $domain->getPhpVersion();
            $openBasedir = $php->getDomainDirectives($domain)['open_basedir']
                ?? ($version === null ? null : $php->getCustomIniSettings($version)['open_basedir'] ?? null)
                ?? '';
            $htaccess = LiteSpeedPhpCookieIsolation::htaccessOpenBasedir($this->htaccessOf($domain, $user));
        } catch (\Throwable $e) {
            Log::warning('Cookie isolation prepend not named: the domain\'s PHP settings could not be read', [
                'domain' => $domain->domain,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
        if (LiteSpeedPhpCookieIsolation::openBasedirAllows($openBasedir, $prepend)
            && LiteSpeedPhpCookieIsolation::openBasedirAllows($htaccess, $prepend)) {
            return true;
        }
        Log::warning('Cookie isolation prepend not named: open_basedir keeps PHP from opening it', [
            'domain' => $domain->domain,
            'open_basedir' => $openBasedir,
            'htaccess' => $htaccess,
        ]);

        return false;
    }

    /** The document root's .htaccess, read inside the home without following a link; empty when there is none. */
    private function htaccessOf(Domain $domain, User $user): string
    {
        $home = rtrim($this->system->homesDirPath(), '/').'/'.$user->username;
        $path = $home.'/'.ltrim(rtrim($domain->getDocumentRoot(), '/').'/.htaccess', '/');
        $process = $this->system->runProcess(Privileged::account()->readInHome($home, $path));

        return $process->isSuccessful() ? $process->getOutput() : '';
    }

    /** lswsctrl in sites-http, or in the shared PHP server behind the front. */
    private function litespeedControl(string $verb): array
    {
        $services = Privileged::engineServices($this->system->composeFilePath());

        return $this->behindFront() ? $services->phpServerLitespeedControl($verb) : $services->litespeedControl($verb);
    }

    public function createDomainConfig(Domain $domain): void
    {
        $this->rebuildConfig();
    }

    private function getVersion(): ?string
    {
        return (new WebserverVersion($this->system))->litespeed($this->getSlug());
    }

    /**
     * The reset runs the admin tools of the server on 80/443. Behind nginx-proxy that server is nginx, so the command
     * failed and its shell output, the engine's own paths included, came back as the answer; such a server publishes no
     * admin panel either, so there is no password to reset.
     */
    public function resetWebPanelPassword(): string
    {
        if ($this->behindFront()) {
            $name = $this->getSlug() === 'openlitespeed' ? 'OpenLiteSpeed' : 'LiteSpeed';
            throw new \RuntimeException("{$name} serves PHP sites behind nginx-proxy here and publishes no admin panel, so it has no panel password to reset.");
        }
        $newPassword = Str::random(16);

        $this->system->exec(
            Privileged::engineServices($this->system->composeFilePath())->litespeedResetAdminPassword(),
            [RootEngineServices::LITESPEED_PASSWORD => $newPassword],
        );

        return $newPassword;
    }

    public function validateSerialNumberForConfig(string $serialNumber): void
    {
        $this->validateSerialNumber($serialNumber);
    }

    public function updateConfig(string $name, string $value): void
    {
        if ($name !== 'serial_number') {
            throw new \Exception('Unsupported config entry for current webserver');
        }

        $this->validateSerialNumber($value);
        $this->updateSerialNumber($value);
    }

    private function getSerialNumber(): string
    {
        $filePath = $this->system->engineDirPath().'/webserver-config/'.$this->getSlug().'/serial.no';
        if (! $this->system->filesystem()->fileExists($filePath)) {
            return '';
        }

        return $this->system->filesystem()->fileGetContents($filePath);
    }

    private function validateSerialNumber(string $serialNumber): void
    {
        $configDir = $this->system->engineDirPath().'/webserver-config/'.$this->getSlug();
        $this->system->filesystem()->filePutContents($configDir.'/serial.no.tmp', $serialNumber, '994:994');
        try {
            $this->system->exec(Privileged::docker()->checkLiteSpeedSerial("{$configDir}/serial.no.tmp"));
        } catch (DockerErrorException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::warning('LiteSpeed serial number validation failed', [
                'error' => $e->getMessage(),
            ]);
            throw ValidationException::withMessages([
                'serial_number' => 'The LiteSpeed serial number is invalid.',
            ]);
        }
    }

    private function updateSerialNumber(string $serialNumber): void
    {
        $configDir = $this->system->engineDirPath().'/webserver-config/'.$this->getSlug();
        $configFiles = $this->system->filesystem()->ls($configDir);

        if (! in_array('serial.no', $configFiles)) {
            $this->system->filesystem()->filePutContents($configDir.'/serial.no', $serialNumber, '994:994');
            $this->reload();

            return;
        }

        $this->backUpSerialFiles($configDir);

        $this->system->filesystem()->filePutContents($configDir.'/serial.no', $serialNumber, '994:994');
        $this->system->exec(Privileged::engineServices($this->system->composeFilePath())->litespeedConfigTest());
        $this->reload();

        $this->pruneSerialBackups($configDir);
    }

    private function backUpSerialFiles(string $configDir): void
    {
        $backupFileSuffix = '.bak'.time();
        $moveFiles = [
            "{$configDir}/serial.no" => "{$configDir}/serial.no{$backupFileSuffix}",
            "{$configDir}/license.key" => "{$configDir}/license.key{$backupFileSuffix}",
            "{$configDir}/trial.key" => "{$configDir}/trial.key{$backupFileSuffix}",
        ];

        foreach ($moveFiles as $from => $to) {
            $this->system->runProcess(Privileged::files()->move($from, $to));
        }
    }

    /** Removes the serial.no backups older than the newest ten; license and trial key backups are kept. */
    private function pruneSerialBackups(string $configDir): void
    {
        foreach ($this->serialBackupsToRemove($this->system->filesystem()->ls($configDir)) as $removeSuffix) {
            $this->system->runProcess(Privileged::files()->remove("{$configDir}/serial.no.bak{$removeSuffix}"));
        }
    }

    /**
     * The timestamp suffixes of the serial.no backups after the newest ten.
     *
     * @param  array<string>  $configFiles
     * @return list<string>
     */
    private function serialBackupsToRemove(array $configFiles): array
    {
        $suffixes = [];
        foreach ($configFiles as $filename) {
            if (preg_match('/^serial\.no\.bak(\d+)$/', $filename, $match)) {
                $suffixes[] = $match[1];
            }
        }
        rsort($suffixes, SORT_NUMERIC);

        return array_slice($suffixes, 10);
    }

    /**
     * Each bind address's domains with their alternative names, and every domain, in user order.
     *
     * @param  array<User>  $users
     * @param  ?array<Domain>  $domains  the domains to serve, or null for every domain the users have
     * @return array{0: array<string, array<string, array<string>>>, 1: array<Domain>}
     */
    private function listenersByIp(array $users, ?array $domains): array
    {
        $allDomains = [];

        $listeners = [];
        foreach ($users as $user) {
            // Behind nginx-proxy only PHP hosting sites reach this webserver; Docker and git projects go to their own container.
            if ($this->behindFront() && ! PhpServer::servesUser($user)) {
                continue;
            }
            $aliasesByDomain = [];
            foreach ($this->domainsOf($user, $domains) as $domain) {
                // The vhost is rendered from the account read here: a lazy read later finds no user once another
                // project's delete has taken it, and that failed this whole rebuild and the task that asked for it.
                $domain->setRelation('user', $user);
                $aliasesByDomain[$domain->domain] = $domain->getVhostAltNames();
                $allDomains[] = $domain;
            }
            // Behind nginx-proxy one loopback listener serves every site; the front owns the account addresses.
            $ips = $this->behindFront()
                ? ['ipv4' => [PhpServer::LISTEN_HOST], 'ipv6' => []]
                : $user->getBindIpAddresses();
            $listeners = $this->withListenerDomains($listeners, $ips, $aliasesByDomain);
        }

        // Behind nginx-proxy the loopback listener is the PHP webserver's only one, and webserver.sh waits for it on
        // 8098; with no PHP site it would have no domain to come from, so it is written with the fallback alone.
        if ($this->behindFront()) {
            $listeners[PhpServer::LISTEN_HOST] ??= [];
        }

        return [$listeners, $allDomains];
    }

    /**
     * @param  ?array<Domain>  $domains
     * @return array<Domain>
     */
    private function domainsOf(User $user, ?array $domains): array
    {
        if ($domains === null) {
            return $user->getDomains();
        }

        return array_filter($domains, fn (Domain $domain) => (int) $domain->user_id === (int) $user->id);
    }

    /**
     * @param  array<string, array<string, array<string>>>  $listeners
     * @param  array{ipv4: array<string>, ipv6: array<string>}  $ips
     * @param  array<string, array<string>>  $aliasesByDomain
     * @return array<string, array<string, array<string>>>
     */
    private function withListenerDomains(array $listeners, array $ips, array $aliasesByDomain): array
    {
        foreach ($ips['ipv4'] as $ipv4) {
            foreach ($aliasesByDomain as $domainName => $aliases) {
                $listeners[$ipv4][$domainName] = $aliases;
            }
        }
        foreach ($ips['ipv6'] as $ipv6) {
            foreach ($aliasesByDomain as $domainName => $aliases) {
                $listeners[$ipv6][$domainName] = $aliases;
            }
        }

        return $listeners;
    }

    /**
     * (Open)LiteSpeed stops when its config has no listener ("No listener is available, stop server!"), and every site
     * it serves goes down with it. A render with no domain to put on a listener (the last site moved away, or a rename
     * between its steps) keeps one with the fallback alone: loopback behind the front, the default addresses otherwise.
     *
     * @param  array<string, array<string, array<string>>>  $listeners
     * @return array<string, array<string, array<string>>>
     */
    private function neverWithoutListener(array $listeners): array
    {
        if ($listeners !== []) {
            return $listeners;
        }
        $ips = $this->behindFront()
            ? ['ipv4' => [PhpServer::LISTEN_HOST], 'ipv6' => []]
            : User::defaultBindIpAddresses();
        foreach ([...$ips['ipv4'], ...$ips['ipv6']] as $ip) {
            $listeners[$ip] = [];
        }

        return $listeners;
    }

    /**
     * The app proxy's listener maps, its own listeners and its virtual hosts, empty while it is off.
     *
     * @param  ?list<string>  $onDisk  the vhost files there already: their configs are written only when one is missing
     * @return array{0: array<string, array<string>>, 1: array<string>, 2: array<string>}
     */
    private function appLiteListeners(?array $onDisk = null): array
    {
        if (! config('env.APP_LITE_PROXY_ENABLED') || $this->behindFront() || $this->isEdge()) {
            return [[], [], []];
        }

        [$caDomain, $aaDomain] = $this->appLiteDomains();
        $otherListenerMaps = $this->appLiteListenerMaps($caDomain, $aaDomain);
        $otherListeners = $this->appLitePortListeners($caDomain, $aaDomain);
        $otherVhosts = [];
        $otherVhosts[] = $this->getVhostString('app-lite-ca');
        $otherVhosts[] = $this->getVhostString('app-lite-aa');
        if ($onDisk === null || ! in_array('app-lite-ca.conf', $onDisk, true) || ! in_array('app-lite-aa.conf', $onDisk, true)) {
            $this->rebuildAppProxyVirtualHostConfig();
        }

        return [$otherListenerMaps, $otherListeners, $otherVhosts];
    }

    /** @return array{0: string, 1: string} the client and admin area domains, `*` when unset */
    private function appLiteDomains(): array
    {
        /** @var mixed */
        $caDomain = config('env.APP_LITE_CA_DOMAIN');
        if (empty($caDomain) || ! is_string($caDomain)) {
            $caDomain = '*';
        }
        /** @var mixed */
        $aaDomain = config('env.APP_LITE_AA_DOMAIN');
        if (empty($aaDomain) || ! is_string($aaDomain)) {
            $aaDomain = '*';
        }

        return [$caDomain, $aaDomain];
    }

    /** @return array<string, array<string>> the app proxy vhosts served on the IP listeners, by name */
    private function appLiteListenerMaps(string $caDomain, string $aaDomain): array
    {
        $otherListenerMaps = [];
        if (! config('env.APP_LITE_CA_PORT')) {
            $otherListenerMaps['app-lite-ca'] = [$caDomain];
        }
        if (! config('env.APP_LITE_AA_PORT')) {
            $otherListenerMaps['app-lite-aa'] = [$aaDomain];
        }

        return $otherListenerMaps;
    }

    /**
     * @param  array<string, array<string, array<string>>>  $listeners
     * @param  array<string, array<string>>  $otherListenerMaps
     * @param  array<string>  $otherListeners
     */
    private function listenersString(string $listenerTemplate, array $listeners, array $otherListenerMaps, array $otherListeners): string
    {
        $listenersStrings = [];
        $behindFront = $this->behindFront();
        foreach ($listeners as $ip => $listenerDomains) {
            $isv6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? true : false;
            $templateVars = [
                'ip' => $ip,
                'listen_address' => $isv6 ? "[{$ip}]" : $ip,
                'domains' => $listenerDomains,
                'other_listener_maps' => $otherListenerMaps,
                'http_port' => $behindFront ? PhpServer::LISTEN_PORT : 80,
                'behind_front' => $behindFront,
            ];
            $listenersStrings[] = Blade::render($listenerTemplate, $templateVars);
        }
        foreach ($otherListeners as $otherListener) {
            $listenersStrings[] = $otherListener;
        }

        return implode("\n", $listenersStrings);
    }

    /**
     * @param  array<Domain>  $allDomains
     * @return array<string>
     */
    private function domainVirtualHosts(array $allDomains, string $virtualHostTemplate, string $virtualHostConfigTemplate): array
    {
        $cacheEnabled = empty(Setting::get('disable-lscache'));
        $virtualHosts = [];
        foreach ($allDomains as $domain) {
            $virtualHosts[] = $this->domainVirtualHost($domain, $cacheEnabled, $virtualHostTemplate, $virtualHostConfigTemplate);
        }

        return $virtualHosts;
    }

    /**
     * An edge server's vhost for a Docker project: TLS ends at the listener, and everything goes to the internal
     * nginx-proxy on loopback. Only the vhost config is a proxy; the main-config entry is the edge virtualhost
     * template, whose document root holds nothing but the ACME challenge.
     */
    private function edgeDockerVirtualHost(Domain $domain): string
    {
        $slug = $this->getSlug();
        $extension = $slug === 'litespeed' ? 'xml' : 'conf';
        $template = $this->system->filesystem()->fileGetContents(
            $this->system->templatesDirPath()."/edge/vhostconf-{$slug}-docker.blade.php"
        );
        $config = Blade::render($template, [
            'slug' => $slug,
            ...$this->edgeDockerTemplateVars($domain),
        ]);
        $configPath = $this->system->engineDirPath()."/webserver-config/{$slug}/vhosts/{$domain->domain}.{$extension}";
        $this->system->filesystem()->filePutContents($configPath, $config, '994:994');
        $this->system->exec(Privileged::files()->makeDirectories(
            $this->system->engineDirPath()."/webserver-logs/{$slug}/{$domain->domain}"
        ));

        $entry = $this->system->filesystem()->fileGetContents(
            $this->system->templatesDirPath()."/edge/virtualhost-{$slug}-docker.blade.php"
        );

        return Blade::render($entry, ['domain' => $domain->domain]);
    }

    /** The edge server's catch-all vhost config: `fallback *` maps here, and everything goes to the internal proxy. */
    private function rebuildEdgePanelVirtualHostConfig(): void
    {
        $slug = $this->getSlug();
        $template = $this->system->filesystem()->fileGetContents(
            $this->system->templatesDirPath()."/edge/vhostconf-{$slug}-panel.blade.php"
        );
        $config = Blade::render($template, ['slug' => $slug, ...$this->edgePanelTemplateVars()]);
        $configPath = $this->system->engineDirPath()."/webserver-config/{$slug}/vhosts/fallback.".($slug === 'litespeed' ? 'xml' : 'conf');
        $this->system->filesystem()->filePutContents($configPath, $config, '994:994');
        $this->system->exec(Privileged::files()->makeDirectories(
            $this->system->engineDirPath()."/webserver-logs/{$slug}/fallback"
        ));
    }

    /**
     * The proxy "external app" the edge server's Docker-project vhosts name: one entry in the main config while this
     * server is the edge, removed when it is not.
     */
    private function applyEdgeProxyProcessor(): void
    {
        $slug = $this->getSlug();
        if ($slug === 'litespeed') {
            $this->applyLitespeedEdgeProxyProcessor();

            return;
        }

        $configPath = $this->system->engineDirPath().'/webserver-config/openlitespeed/httpd_config.conf';
        $config = $this->system->filesystem()->fileGetContents($configPath);
        $hadBlock = str_contains($config, '# panelalpha-edge-proxy-begin');
        $config = preg_replace('/# panelalpha-edge-proxy-begin.*?# panelalpha-edge-proxy-end\s*/s', '', $config) ?? $config;
        if (! $this->isEdge()) {
            if ($hadBlock) {
                $this->system->filesystem()->filePutContents($configPath, trim($config)."\n");
            }

            return;
        }
        $block = "# panelalpha-edge-proxy-begin\n"
            ."extprocessor proxy-nginx-proxy {\n"
            ."  type                    proxy\n"
            .'  address                 http://'.ProxyServer::internalUpstream()."\n"
            ."  maxConns                100\n"
            ."  initTimeout             60\n"
            ."  retryTimeout            0\n"
            ."  respBuffer              0\n"
            ."  autoStart               1\n"
            ."}\n"
            .'# panelalpha-edge-proxy-end';
        $this->system->filesystem()->filePutContents($configPath, trim($config)."\n\n".$block."\n");
    }

    private function applyLitespeedEdgeProxyProcessor(): void
    {
        $configPath = $this->system->engineDirPath().'/webserver-config/litespeed/httpd_config.xml';
        $config = $this->system->filesystem()->fileGetContents($configPath);
        $hadBlock = str_contains($config, '<!-- panelalpha-edge-proxy-begin -->');
        $config = preg_replace('/<!-- panelalpha-edge-proxy-begin -->.*?<!-- panelalpha-edge-proxy-end -->\s*/s', '', $config) ?? $config;
        if (! $this->isEdge()) {
            if ($hadBlock) {
                $this->system->filesystem()->filePutContents($configPath, $config);
            }

            return;
        }
        $block = "<!-- panelalpha-edge-proxy-begin -->\n"
            ."<extProcessor>\n"
            ."  <name>proxy-nginx-proxy</name>\n"
            ."  <type>proxy</type>\n"
            .'  <address>'.ProxyServer::internalUpstream()."</address>\n"
            ."  <maxConns>100</maxConns>\n"
            ."  <initTimeout>60</initTimeout>\n"
            ."  <retryTimeout>0</retryTimeout>\n"
            ."  <respBuffer>0</respBuffer>\n"
            ."  <autoStart>1</autoStart>\n"
            ."</extProcessor>\n"
            .'<!-- panelalpha-edge-proxy-end -->';
        // The image's own httpd_config.xml has no extProcessorList on a fresh install, so the list is created when it
        // is missing rather than the entry being silently dropped (its handler is what the vhosts' context names).
        if (preg_match('/(<extProcessorList>\s*)/', $config) === 1) {
            $newConfig = preg_replace('/(<extProcessorList>\s*)/', '$1'.$block."\n", $config, 1);
        } else {
            $newConfig = preg_replace(
                '/(\s*<\/httpServerConfig>)/',
                "\n<extProcessorList>\n".$block."\n</extProcessorList>\n".'$1',
                $config,
                1
            );
        }
        if ($newConfig === null) {
            throw new \Exception('Could not add the internal proxy to LiteSpeed httpd_config.xml');
        }
        $this->system->filesystem()->filePutContents($configPath, $newConfig);
    }

    /** The domain's own LSCache store, created for the account while the cache is on. */
    private function prepareCacheStore(User $user, Domain $domain, bool $cacheEnabled): string
    {
        $cacheStorePath = $this->system->projectHomeDirPath($user->username).'/'.$domain->domain.'/.lscache';
        if ($cacheEnabled) {
            $this->system->runProcess(Privileged::files()->makeDirectories($cacheStorePath));
            // By number: the root broker that runs chown has no group per account, so a name is an invalid group.
            $gid = $user->getGid();
            $this->system->runProcess(Privileged::files()->changeOwnerRecursively($gid === null ? 'nobody' : "nobody:{$gid}", $cacheStorePath));
        }

        return $cacheStorePath;
    }

    /**
     * @param  array<string, mixed>  $templateVars
     * @return array<string, mixed>
     */
    private function withServableCertificate(array $templateVars, string $certDir, string $domainName): array
    {
        $keyFile = "{$certDir}/{$domainName}.key";
        $pemFile = "{$certDir}/{$domainName}.pem";
        $templateVars['ssl_enabled'] = true;
        $templateVars['ssl_cert_pem_file'] = $pemFile;
        $templateVars['ssl_cert_key_file'] = $keyFile;

        return $templateVars;
    }

    /**
     * The domains' virtual hosts, then the fallback, written first, and the app proxy's.
     *
     * @param  array<string>  $virtualHosts
     * @param  array<string>  $otherVhosts
     * @param  ?list<string>  $onDisk  the vhost files there already: the fallback's is written only when it is missing
     */
    private function virtualHostsString(array $virtualHosts, array $otherVhosts, ?array $onDisk = null): string
    {
        if ($onDisk === null || ! in_array('fallback.conf', $onDisk, true)) {
            if ($this->isEdge()) {
                $this->rebuildEdgePanelVirtualHostConfig();
            } else {
                $this->rebuildFallbackVirtualHostConfig();
            }
        }
        $virtualHosts[] = $this->fallbackVirtualHost();

        foreach ($otherVhosts as $otherVhost) {
            $virtualHosts[] = $otherVhost;
        }

        return implode("\n", $virtualHosts);
    }

    /** @param  array<string, string>  $appProxyVars */
    private function writeAppProxyVirtualHostConfig(string $name, string $docRoot, string $proxyHost, string $proxyPort, array $appProxyVars): void
    {
        $logDir = $this->system->engineDirPath().'/webserver-logs/'.$this->getSlug().'/'.$name;
        $virtualHostConfigPath = $this->system->engineDirPath().'/webserver-config/'.$this->getSlug().'/vhosts/'.$name.'.conf';
        $virtualHostConfig = $this->getProxyVhostConfigString(
            'proxy-'.$name,
            $docRoot,
            $logDir,
            $proxyHost,
            $proxyPort,
            $appProxyVars['ws_rewrite_proxy_host'],
            $appProxyVars['ws_rewrite_proxy_port'],
        );
        $this->system->filesystem()->filePutContents($virtualHostConfigPath, $virtualHostConfig, '994:994');
        $this->system->exec(Privileged::files()->makeDirectories($logDir));
    }

    /**
     * Which peer may name the visitor in X-Forwarded-For. Behind nginx-proxy that is the front on loopback, which sends
     * the address it saw alone; anywhere else nobody: with the setting left out (Open)LiteSpeed believes the header
     * from any of its own addresses, so a request made on the server could name any visitor, and it takes the FIRST
     * address of the list, which a visitor writes even through Cloudflare, so Cloudflare's ranges are not trusted.
     * The setting is `useIpInProxyHeader`, and the trusted address is the server-level accessControl's `T` entry:
     * (Open)LiteSpeed reads the first accessControl.
     */
    private function withRealIpConfig(string $config): string
    {
        return $this instanceof Openlitespeed
            ? self::openlitespeedRealIpConfig($config, $this->behindFront())
            : self::litespeedRealIpConfig($config, $this->behindFront());
    }

    public static function openlitespeedRealIpConfig(string $config, bool $trustFront): string
    {
        $config = preg_replace('/# panelalpha-cloudflare-realip-begin.*?# panelalpha-cloudflare-realip-end\s*/s', '', $config) ?? $config;
        $block = "# panelalpha-cloudflare-realip-begin\nuseIpInProxyHeader ".($trustFront ? 2 : 0)."\n";
        if (preg_match('/^accessControl\s*\{.*?^\}/ms', $config, $match, PREG_OFFSET_CAPTURE) === 1) {
            $acl = preg_replace_callback(
                '/^(\s*allow\s+)(.*)$/m',
                fn (array $allow) => $allow[1].self::withFrontEntry($allow[2], $trustFront),
                $match[0][0],
                1,
                $found,
            ) ?? $match[0][0];
            if ($found === 0) {
                $acl = preg_replace('/\}$/', '  allow '.self::withFrontEntry('ALL', $trustFront)."\n}", $acl) ?? $acl;
            }
            $config = substr_replace($config, $acl, $match[0][1], strlen($match[0][0]));
        } else {
            $block .= "accessControl {\n  allow ".self::withFrontEntry('ALL', $trustFront)."\n}\n";
        }

        return trim($config)."\n\n".$block."# panelalpha-cloudflare-realip-end\n";
    }

    public static function litespeedRealIpConfig(string $config, bool $trustFront): string
    {
        $config = preg_replace('/<!-- panelalpha-cloudflare-realip-begin -->.*?<!-- panelalpha-cloudflare-realip-end -->\s*/s', '', $config) ?? $config;
        $setting = "<!-- panelalpha-cloudflare-realip-begin -->\n<useIpInProxyHeader>".($trustFront ? 2 : 0)
            ."</useIpInProxyHeader>\n<!-- panelalpha-cloudflare-realip-end -->";
        $newConfig = preg_replace('/(<httpServerConfig>)(\s*)/', '$1$2'.$setting.'$2', $config, 1, $placed);
        if ($newConfig === null || $placed === 0) {
            throw new \Exception('Could not set which proxy LiteSpeed trusts in httpd_config.xml');
        }

        $allow = fn (string $entries) => '<allow>'.self::withFrontEntry($entries, $trustFront).'</allow>';
        if (preg_match('#<security>.*?</security>#s', $newConfig, $security, PREG_OFFSET_CAPTURE) !== 1) {
            return preg_replace('#</httpServerConfig>#', "  <security>\n    <accessControl>\n      ".$allow('ALL')
                ."\n    </accessControl>\n  </security>\n</httpServerConfig>", $newConfig, 1) ?? $newConfig;
        }
        $section = $security[0][0];
        if (preg_match('#<accessControl>.*?</accessControl>#s', $section, $acl) === 1) {
            $newAcl = preg_replace_callback('#<allow>(.*?)</allow>#s', fn (array $m) => $allow($m[1]), $acl[0], 1, $found) ?? $acl[0];
            if ($found === 0) {
                $newAcl = str_replace('</accessControl>', '  '.$allow('ALL')."\n      </accessControl>", $newAcl);
            }
            $section = str_replace($acl[0], $newAcl, $section);
        } else {
            $section = str_replace('</security>', "  <accessControl>\n      ".$allow('ALL')."\n    </accessControl>\n  </security>", $section);
        }

        return substr_replace($newConfig, $section, $security[0][1], strlen($security[0][0]));
    }

    /** The allow list with the front's loopback marked trusted (`T`) behind the front, and without it anywhere else. */
    private static function withFrontEntry(string $entries, bool $trustFront): string
    {
        $front = PhpServer::LISTEN_HOST.'T';
        $kept = array_values(array_filter(
            array_map('trim', explode(',', $entries)),
            fn (string $entry) => $entry !== '' && $entry !== $front,
        ));
        if ($kept === []) {
            $kept = ['ALL'];
        }
        if ($trustFront) {
            $kept[] = $front;
        }

        return implode(', ', $kept);
    }
}
