<?php

namespace App\System\Services\Webserver;

use App\Models\Domain;
use App\Models\Setting;
use App\System\Privileged;
use Illuminate\Support\Facades\Blade;

class Apache extends AbstractWebserver implements WebserverInterface
{
    public function getDetails(): array
    {
        return [
            'name' => 'Apache',
            'version' => (new WebserverVersion($this->system))->apache(),
            'slug' => 'apache',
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
        $this->rebuildAppProxyConfig();
        $this->rebuildDomainConfigs($domains);
    }

    private function rebuildMainConfig(): void
    {
        $confPath = $this->system->engineDirPath().'/webserver-config/apache/httpd.conf';
        $confTemplatePath = $this->system->engineDirPath().'/templates/webserver-apache.blade.php';
        $confTemplate = $this->system->filesystem()->fileGetContents($confTemplatePath);

        $modseConfig = Setting::getModsecConfig();

        $ips = $this->getAllIpsVars();
        $templateVars = [
            ...$this->getSslCertVars(),
            ...$this->listenVars(['ipv4' => $ips['ips_v4'], 'ipv6' => $ips['ips_v6']]),
        ];
        // Behind nginx-proxy the front runs ModSecurity; a second pass here would only double every block.
        $templateVars['modsecurity_enabled'] = ! $templateVars['behind_front'] && $modseConfig['mode'] !== 'off';
        $templateVars['edge_catch_all'] = $this->isEdge() ? $this->edgeCatchAll() : '';
        $conf = Blade::render($confTemplate, $templateVars);
        $this->system->filesystem()->filePutContents($confPath, $conf);
    }

    private function rebuildAppProxyConfig(): void
    {
        $confPath = $this->system->engineDirPath().'/webserver-config/apache/vhosts/app-lite.conf';
        $appLiteProxyEnabled = (bool) config('env.APP_LITE_PROXY_ENABLED');
        if ($this->isEdge()) {
            // The edge server's catch-all is in httpd.conf itself (edgeCatchAll()); an app proxy file left from
            // before would be read after it and only duplicate a vhost.
            $this->system->runProcess(Privileged::files()->removeIfExists($confPath));
            $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/apache/app-lite'));

            return;
        }
        if (! $appLiteProxyEnabled || $this->behindFront()) {
            $this->system->runProcess(Privileged::files()->removeIfExists($confPath));

            return;
        }

        $confTemplatePath = $this->system->engineDirPath().'/templates/virtualHost-apache-app-lite.blade.php';
        $confTemplate = $this->system->filesystem()->fileGetContents($confTemplatePath);

        $templateVars = [
            ...$this->getAppProxyVars(),
            ...$this->getAllIpsVars(),
            ...$this->getSslCertVars(),
        ];

        $virtualHost = Blade::render($confTemplate, $templateVars);
        $this->system->filesystem()->filePutContents($confPath, $virtualHost);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/apache/app-lite'));
    }

    /**
     * The edge server's catch-all: the bare host IP, the panel and every name no site claims, forwarded to the internal
     * nginx-proxy as on the other edges. Apache gives an unmatched name to the first vhost of its address, so this is
     * rendered into httpd.conf ahead of the vhosts directory, whose file order a domain name can win (`abc.test.conf`
     * sorts before `app-lite.conf`), and no vhost may claim every name with `ServerAlias *`.
     */
    private function edgeCatchAll(): string
    {
        $template = $this->system->filesystem()->fileGetContents(
            $this->system->templatesDirPath().'/edge/virtualHost-apache-panel.blade.php'
        );

        return Blade::render($template, ['slug' => 'apache', ...$this->edgePanelTemplateVars()]);
    }

    public function reload(bool $rebindIpListeners = false): void
    {
        $services = Privileged::engineServices($this->system->composeFilePath());
        $this->system->exec($this->behindFront() ? $services->phpServerApacheGraceful() : $services->apacheGraceful());
    }

    public function restart(): void
    {
        $services = Privileged::engineServices($this->system->composeFilePath());
        $this->system->exec($this->behindFront() ? $services->phpServerApacheRestart() : $services->apacheRestart());
    }

    public function createDomainConfig(Domain $domain): void
    {
        if ($this->isEdge() && $domain->getUser()->getTemplate() === 'dind') {
            $this->createDockerDomainConfig($domain);

            return;
        }

        $virtualHostTemplate = file_get_contents($this->system->templatesDirPath().'/virtualHost-apache.blade.php');

        $templateVars = $this->domainTemplateVars($domain);
        $virtualHost = Blade::render($virtualHostTemplate, $templateVars);
        $virtualHostPath = $this->system->engineDirPath().'/webserver-config/apache/vhosts/'.$domain->domain.'.conf';
        // Renamed into place, as NginxProxy::createDomainConfig() writes its vhost: two renders at once never mix.
        $this->system->filesystem()->writeFileReplacingPath($virtualHostPath, $virtualHost);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/apache/'.$domain->domain));
    }

    /** Apache loads the `.crt` its own certificate store holds, not nginx's `.pem`. */
    protected function edgeHasCertificate(\App\System\Project\Domain $connection): bool
    {
        return $connection->hasSslCertificate();
    }

    /**
     * The edge server's vhost for a Docker project: TLS with the project's own certificate, then everything, upgrades
     * included, to the internal nginx-proxy on loopback.
     */
    private function createDockerDomainConfig(Domain $domain): void
    {
        $template = file_get_contents($this->system->templatesDirPath().'/edge/virtualHost-apache-docker.blade.php');
        $virtualHost = Blade::render($template, [
            'slug' => 'apache',
            ...$this->edgeDockerTemplateVars($domain),
            'https_port' => 443,
        ]);
        $virtualHostPath = $this->system->engineDirPath().'/webserver-config/apache/vhosts/'.$domain->domain.'.conf';
        // Renamed into place, as NginxProxy::createDomainConfig() writes its vhost: two renders at once never mix.
        $this->system->filesystem()->writeFileReplacingPath($virtualHostPath, $virtualHost);

        $this->system->exec(Privileged::files()->makeDirectories($this->system->engineDirPath().'/webserver-logs/apache/'.$domain->domain));
    }

    /** @return array<string, mixed> */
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
        $behindFront = $templateVars['behind_front'];
        $templateVars = array_merge(
            $templateVars,
            // The front answers ACME challenges and terminates TLS for a site behind it.
            $behindFront ? ['http_acme_challenges_enabled' => false, 'http_acme_challenges_dir' => ''] : $this->httpAcmeChallengeTemplateVars($domain),
            ApacheCookieIsolation::templateVars(CookieScope::forDomain($domain, $user, false)),
            $this->siteRedirectTemplateVars($domain, $behindFront),
        );
        if (! $behindFront && $connection->hasSslCertificate()) {
            $templateVars = $this->withSslCertificate($templateVars, $project->projectDirPath().'/ssl-certs', $domain->domain);
        }

        return $templateVars;
    }

    /**
     * @param  array<string, mixed>  $templateVars
     * @return array<string, mixed>
     */
    private function withSslCertificate(array $templateVars, string $certDir, string $domainName): array
    {
        $keyFile = "{$certDir}/{$domainName}.key";
        $crtFile = "{$certDir}/{$domainName}.crt";
        $caFile = "{$certDir}/{$domainName}.ca";
        $templateVars['ssl_enabled'] = true;
        $templateVars['ssl_cert_file'] = $crtFile;
        $templateVars['ssl_cert_key_file'] = $keyFile;
        $templateVars['ssl_cert_ca_file'] = $caFile;

        return $templateVars;
    }

    public function rebuildDomainConfig(Domain $domain): void
    {
        $this->createDomainConfig($domain);
    }

    public function deleteDomainConfig(string $domainName): void
    {
        $dir = $this->system->engineDirPath().'/webserver-config/apache/vhosts';
        $configFile = $dir.'/'.$domainName.'.conf';
        $this->system->exec(Privileged::files()->removeIfExists($configFile));
    }

    /** The glob stays a glob; the name is a positional argument, never shell. */
    public function deleteDomainsConfigs(array $domainNames): void
    {
        $dir = $this->system->engineDirPath().'/webserver-config/apache/vhosts';
        foreach ($domainNames as $domainName) {
            $configFile = $dir.'/'.$domainName.'.conf';
            $this->system->exec(Privileged::scripts()->removeStartingWith($configFile));
        }
    }

    public function toggleModsecurity(): void
    {
        $this->rebuildMainConfig();
        $this->restartForModsecurity();
    }
}
