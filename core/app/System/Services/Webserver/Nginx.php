<?php

namespace App\System\Services\Webserver;

use App\Models\Domain;
use App\Models\Setting;
use App\System\Privileged;
use Illuminate\Support\Facades\Blade;

class Nginx extends AbstractWebserver implements WebserverInterface
{
    private const COOKIE_ISOLATION_IMPORT = 'js_import pa_cookie_isolation';

    public function getDetails(): array
    {
        return [
            'name' => 'Nginx',
            'version' => (new WebserverVersion($this->system))->nginx(),
            'slug' => 'nginx',
            'metadata' => [],
        ];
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
        $this->rebuildMainConfig();
        $this->nginxConfig()->batch(function () use ($domains): void {
            $this->rebuildAppProxyConfig();
            $this->rebuildDomainConfigs($domains);
        });
    }

    /** Behind nginx-proxy it runs in sites-backend, which has no config test of its own. */
    protected function nginxTestService(): ?string
    {
        return ! $this->behindFront() && $this->runsAsFront() ? 'sites-http' : null;
    }

    private function rebuildMainConfig(): void
    {
        $confPath = $this->system->engineDirPath().'/webserver-config/nginx/nginx.conf';
        $confTemplatePath = $this->system->engineDirPath().'/templates/webserver-nginx.blade.php';
        $confTemplate = $this->system->filesystem()->fileGetContents($confTemplatePath);

        $modseConfig = Setting::getModsecConfig();
        $ips = $this->getAllIpsVars();
        $templateVars = [
            ...$this->getFallbackVars(),
            ...$this->getSslCertVars(),
            ...$this->listenVars(['ipv4' => $ips['ips_v4'], 'ipv6' => $ips['ips_v6']]),
        ];
        // Behind nginx-proxy the front runs ModSecurity and the panel's catch-all; this server only serves PHP sites.
        $templateVars['modsecurity_enabled'] = ! $templateVars['behind_front'] && $modseConfig['mode'] !== 'off';
        if ($templateVars['behind_front']) {
            $templateVars['fallback_proxy'] = false;
        }
        if ($this->isEdge()) {
            // As the edge server this front's own default server is the panel's catch-all, and it forwards to the
            // internal nginx-proxy rather than to the panel, so one code path answers every name no site claims.
            $templateVars['fallback_proxy'] = true;
            $templateVars['fallback_proxy_host'] = $this->edgeProxyVars()['edge_proxy_host'];
            $templateVars['fallback_proxy_port'] = $this->edgeProxyVars()['edge_proxy_port'];
            $templateVars['edge_upstream'] = true;
        }
        $conf = Blade::render($confTemplate, $templateVars);
        $this->writeCookieIsolationScript();
        $this->system->filesystem()->filePutContents($confPath, $conf);
    }

    private function writeCookieIsolationScript(): void
    {
        $source = $this->system->templatesDirPath().'/webserver-config/nginx/njs/cookie-isolation.js';
        $target = $this->system->engineDirPath().'/webserver-config/nginx/njs/cookie-isolation.js';

        $this->system->filesystem()->filePutContents($target, $this->system->filesystem()->fileGetContents($source));
    }

    private function rebuildAppProxyConfig(): void
    {
        $confPath = $this->system->engineDirPath().'/webserver-config/nginx/vhosts/app-lite.conf';
        $appLiteProxyEnabled = (bool) config('env.APP_LITE_PROXY_ENABLED');
        if (! $appLiteProxyEnabled || $this->behindFront()) {
            $this->system->runProcess(Privileged::files()->removeIfExists($confPath));

            return;
        }

        $confTemplatePath = $this->system->engineDirPath().'/templates/virtualHost-nginx-app-lite.blade.php';
        $confTemplate = $this->system->filesystem()->fileGetContents($confTemplatePath);

        $templateVars = [
            ...$this->getAppProxyVars(),
            ...$this->getAllIpsVars(),
            ...$this->getSslCertVars(),
        ];

        $virtualHost = Blade::render($confTemplate, $templateVars);
        $this->nginxConfig()->write($confPath, $virtualHost);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/nginx/app-lite'));
    }

    /**
     * @see NginxProxy::needsIpListenerRebind()
     */
    public function needsIpListenerRebind(): bool
    {
        $confPath = $this->system->engineDirPath().'/webserver-config/nginx/nginx.conf';
        try {
            $contents = $this->system->filesystem()->fileGetContents($confPath);
        } catch (\Throwable $e) {
            return true;
        }

        return (bool) preg_match('/^\s*listen\s+80(\s+default_server)?\s*;/m', $contents)
            || (bool) preg_match('/^\s*listen\s+443\s+ssl(\s+default_server)?\s*;/m', $contents);
    }

    /** A rebind restarts the container from the host: `/etc/init.d/nginx restart` inside it exits PID 1 and loops. */
    public function reload(bool $rebindIpListeners = false): void
    {
        if ($this->behindFront()) {
            // Behind the front it listens on 127.0.0.1:8098 only, so there is never an address to rebind.
            $this->system->exec(Privileged::engineServices($this->system->composeFilePath())->phpServerNginxReload());

            return;
        }
        if ($rebindIpListeners) {
            $this->system->webserver()->restartWebserverContainerFromHost();

            return;
        }
        $this->reloadNginx();
    }

    public function restart(): void
    {
        if ($this->behindFront()) {
            $this->reload();

            return;
        }
        $this->system->webserver()->restartWebserverContainerFromHost();
    }

    public function createDomainConfig(Domain $domain): void
    {
        if ($this->isEdge() && $domain->getUser()->getTemplate() === 'dind') {
            $this->createDockerDomainConfig($domain);

            return;
        }

        $virtualHostTemplate = file_get_contents($this->system->templatesDirPath().'/virtualHost-nginx.blade.php');

        $templateVars = array_merge($this->domainTemplateVars($domain), $this->cookieIsolationTemplateVars($domain));
        $this->ensureCookieIsolationMainConfig($templateVars);
        $virtualHost = Blade::render($virtualHostTemplate, $templateVars);
        $virtualHostPath = $this->system->engineDirPath().'/webserver-config/nginx/vhosts/'.$domain->domain.'.conf';
        $this->nginxConfig()->write($virtualHostPath, $virtualHost);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/nginx/'.$domain->domain));
    }

    /**
     * The edge server's vhost for a Docker project: TLS with the project's own certificate, then everything, upgrades
     * included, to the internal nginx-proxy on loopback.
     */
    private function createDockerDomainConfig(Domain $domain): void
    {
        $template = file_get_contents($this->system->templatesDirPath().'/edge/virtualHost-nginx-docker.blade.php');
        $virtualHost = Blade::render($template, [
            'slug' => 'nginx',
            ...$this->edgeDockerTemplateVars($domain),
            'https_ports' => [443],
        ]);
        $virtualHostPath = $this->system->engineDirPath().'/webserver-config/nginx/vhosts/'.$domain->domain.'.conf';
        $this->nginxConfig()->write($virtualHostPath, $virtualHost);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/nginx/'.$domain->domain));
    }

    /**
     * @return array<string, mixed>
     */
    private function cookieIsolationTemplateVars(Domain $domain): array
    {
        $scope = CookieScope::forDomain($domain, $domain->getUser(), false);

        return [...CookieIsolation::directives($scope), ...NginxCookieIsolation::templateVars($scope)];
    }

    /**
     * Renders the main config first, so a vhost never names directives the config it loads does not.
     *
     * @param  array<string, mixed>  $templateVars
     */
    private function ensureCookieIsolationMainConfig(array $templateVars): void
    {
        if (! empty($templateVars['cookie_isolation_shared_parents']) && ! $this->mainConfigImportsCookieIsolation()) {
            $this->rebuildMainConfig();
        }
    }

    private function mainConfigImportsCookieIsolation(): bool
    {
        try {
            $conf = $this->system->filesystem()->fileGetContents($this->system->engineDirPath().'/webserver-config/nginx/nginx.conf');
        } catch (\Throwable) {
            return false;
        }

        return str_contains($conf, self::COOKIE_ISOLATION_IMPORT);
    }

    /**
     * TLS only with the .pem and .key nginx loads; a .crt alone is not enough.
     *
     * @return array<string, mixed>
     */
    private function domainTemplateVars(Domain $domain): array
    {
        $user = $domain->getUser();
        $ips = $user->getBindIpAddresses();

        $connection = $this->projectDomain($domain);
        $project = $connection->project();

        $templateVars = [
            'domain' => $domain->domain,
            'aliases' => $domain->getVhostAltNames(),
            'relative_document_root' => $domain->getDocumentRoot(),
            'user' => $user->username,
            'suspended' => $user->status === 'suspended',
            ...$this->listenVars($ips),
            'php_port' => $this->phpPortForVersion($domain->getPhpVersion()),
        ];
        if ($templateVars['behind_front']) {
            // The front answers ACME challenges and terminates TLS for a site behind it.
            return [...$templateVars, 'http_acme_challenges_enabled' => false, 'http_acme_challenges_dir' => ''];
        }
        $templateVars = array_merge($templateVars, $this->httpAcmeChallengeTemplateVars($domain), $this->siteRedirectTemplateVars($domain, false));
        if ($connection->hasServableCertificate()) {
            $templateVars = $this->withServableCertificate($templateVars, $project->projectDirPath().'/ssl-certs', $domain->domain);
        }

        return $templateVars;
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

    public function rebuildDomainConfig(Domain $domain): void
    {
        $this->createDomainConfig($domain);
    }

    public function deleteDomainConfig(string $domainName): void
    {
        $dir = $this->system->engineDirPath().'/webserver-config/nginx/vhosts';
        $configFile = $dir.'/'.$domainName.'.conf';
        $this->system->exec(Privileged::files()->removeIfExists($configFile));
    }

    public function deleteDomainsConfigs(array $domainNames): void
    {
        $dir = $this->system->engineDirPath().'/webserver-config/nginx/vhosts';
        foreach ($domainNames as $domainName) {
            $configFile = $dir.'/'.$domainName.'.conf';
            $this->system->exec(Privileged::files()->removeIfExists($configFile));
        }
    }

    public function toggleModsecurity(): void
    {
        $this->rebuildMainConfig();
        $this->restartForModsecurity();
    }
}
