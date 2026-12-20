<?php

namespace App\System\Project\PhpHosting;

use App\Models\Domain;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Privileged\Arguments;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\Services\Service;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class FpmApacheStack implements PhpStack
{
    use FpmPoolSettings;

    /** a2dismod's own @essential_module_list: it disables none of these without a typed confirmation. */
    public const ESSENTIAL_APACHE_MODULES = [
        'alias', 'auth_basic', 'authn_file', 'authz_host', 'authz_user', 'autoindex', 'deflate', 'dir', 'env',
        'filter', 'logio', 'mime', 'negotiation', 'setenvif', 'unixd', 'version', 'watchdog',
    ];

    public function __construct(
        private System $system,
        private ModelsUser $model,
    ) {}

    public function dockerfileTemplateName(): string
    {
        return 'Dockerfile-fpm-apache';
    }

    public function composeTemplateName(): string
    {
        return 'docker-compose.yml-fpm-apache';
    }

    public function applySettings(PhpHosting $project): void
    {
        $this->applyPhpFpmSettings($project);
        (new EnvironmentSetup)->applyRedisSettings($project);
    }

    /** Images built before the account's Apache enabled mod_headers get it here, or a Header line in .htaccess is a 500. */
    public function entrypointInitScripts(PhpHosting $project): array
    {
        return [
            '10-remoteip.sh' => 'a2enmod remoteip 2>/dev/null || true',
            '11-headers.sh' => 'a2enmod headers 2>/dev/null || true',
        ];
    }

    /**
     * The PHP services, then Apache in the foreground after apache2ctl's own setup. A container restart keeps /run,
     * and with it the pid file of an Apache that did not stop cleanly: a start reads it, finds the number taken by
     * another process and refuses ("httpd (pid N) already running"), so the site stays down. s6 runs one Apache, and
     * the run file has already killed what its last session left ({@see Services\S6ServiceManager}), so any pid file is stale.
     */
    public function services(PhpHosting $project): array
    {
        $services = (new FpmStack($this->system, $this->model))->services($project);
        $services[] = new Service(
            'apache2',
            '. /etc/apache2/envvars'."\n"
                .'mkdir -p "$APACHE_RUN_DIR" "$APACHE_LOCK_DIR" "$APACHE_LOG_DIR"'."\n"
                .'rm -f "$APACHE_PID_FILE"'."\n"
                .'exec apache2 -DFOREGROUND',
            ['20-apache.sh' => 'apache2ctl start'],
        );

        return $services;
    }

    public function waitForAllRunning(PhpHosting $project, int $tries = 12, int $intervalSeconds = 5): void
    {
        if ($intervalSeconds < 0 || $intervalSeconds > PHP_INT_MAX) {
            throw new \Exception('Invalid interval');
        }

        do {
            if ($this->confirmApacheRunning($project)) {
                return;
            }
            sleep($intervalSeconds);
        } while (--$tries);

        throw new \Exception('Waited too long for all services to start');
    }

    public function isRunning(PhpHosting $project, string $phpVersion): bool
    {
        return (new FpmStack($this->system, $this->model))->isRunning($project, $phpVersion);
    }

    public function restartPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        (new FpmStack($this->system, $this->model))->restartPhpHandler($project, $phpVersion);
    }

    public function stopLeftoverHandler(PhpHosting $project, string $phpVersion): void
    {
        (new FpmStack($this->system, $this->model))->stopLeftoverHandler($project, $phpVersion);
    }

    public function reloadPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        (new FpmStack($this->system, $this->model))->reloadPhpHandler($project, $phpVersion);
    }

    public function reloadPhpConfig(PhpHosting $project, string $phpVersion): void
    {
        (new FpmStack($this->system, $this->model))->reloadPhpConfig($project, $phpVersion);
    }

    public function isApacheRunning(PhpHosting $project): bool
    {
        try {
            $result = $project->system()->exec($project->execArgv(['service', 'apache2', 'status']));
        } catch (\Exception $e) {
            return false;
        }

        return Str::contains($result, 'apache2 is running');
    }

    public function reloadWebserver(PhpHosting $project): void
    {
        if ($this->isApacheRunning($project)) {
            $this->reloadApache($project);
        }
    }

    public function rebuildDomains(PhpHosting $project): void
    {
        foreach ($this->model->getDomains() as $domain) {
            $this->rebuildDomain($project, $domain);
        }
    }

    public function rebuildDomain(PhpHosting $project, Domain $domain): void
    {
        $projectDomain = $project->project()->domain($domain);
        if ($domain->sslEnabled() && ! $projectDomain->hasSslCertificate()) {
            $projectDomain->generateCertificate();
        }
        $this->createDomainConfig($project, $domain);

        $phpVersion = $domain->getPhpVersion();
        if ($phpVersion) {
            $this->reloadManagedPhpHandler($project, $phpVersion);
        }

        $this->reloadWebserver($project);
    }

    public function createDomainConfig(PhpHosting $project, Domain $domain): void
    {
        $domainName = $domain->domain;

        $templateVars = [
            'user' => $this->model->username,
            'domain' => $domainName,
            'aliases' => $domain->getVhostAltNames(),
            'php_version' => $domain->getPhpVersion(),
        ];
        if ($domain->sslEnabled()) {
            $certDir = '/etc/apache2/ssl-certs';
            $templateVars['ssl_enabled'] = true;
            $templateVars['ssl_cert_file'] = "{$certDir}/{$domainName}.crt";
            $templateVars['ssl_cert_key_file'] = "{$certDir}/{$domainName}.key";
            $templateVars['ssl_cert_ca_file'] = "{$certDir}/{$domainName}.ca";
        }

        $templatesDir = $project->system()->templatesDirPath();
        $templateVars['relative_document_root'] = $domain->getDocumentRoot();
        $domainConfigFile = $project->system()->projectDirPath($project->username())."/apache-sites/{$domainName}.conf";
        $templateConfigFile = "{$templatesDir}/virtualHost-apache-user.blade.php";
        $project->system()->filesystem()->makeFileFromTemplate($domainConfigFile, $templateConfigFile, $templateVars);
    }

    /**
     * @return array<string>
     */
    public function listDomains(PhpHosting $project): array
    {
        $dir = $project->system()->projectDirPath($project->username()).'/apache-sites';
        $domains = [];
        foreach ((new \FilesystemIterator($dir)) as $file) {
            if (! ($file instanceof \SplFileInfo)) {
                continue;
            }
            if ($file->getExtension() === 'conf') {
                $domains[] = substr($file->getFilename(), 0, -5);
            }
        }

        return $domains;
    }

    public function deleteAllDomainsConfigs(PhpHosting $project): void
    {
        $domainConfigsDir = $project->system()->projectDirPath($project->username()).'/apache-sites';
        $project->system()->runProcess(Privileged::fileLines()->emptyDirectory($domainConfigsDir));
    }

    /**
     * @param  array<string>  $domainNames
     */
    public function deleteDomainsConfigs(PhpHosting $project, array $domainNames): void
    {
        foreach ($domainNames as $domainName) {
            $this->deleteDomainConfig($project, $domainName);
        }
    }

    public function deleteDomainConfig(PhpHosting $project, string $domainName): void
    {
        $dir = $project->system()->projectDirPath($project->username()).'/apache-sites';
        $configFile = $dir.'/'.$domainName.'.conf';
        $project->system()->exec(Privileged::files()->removeIfExists($configFile));
    }

    public function reloadApache(PhpHosting $project): void
    {
        $project->system()->exec($project->execArgv(['service', 'apache2', 'reload']));
    }

    public function enableApacheMod(PhpHosting $project, string $mod): void
    {
        $project->system()->exec($project->execArgv(['a2enmod', Arguments::apacheModule($mod)]));
    }

    public function disableApacheMod(PhpHosting $project, string $mod): void
    {
        if (in_array(strtolower(trim($mod)), self::ESSENTIAL_APACHE_MODULES, true)) {
            throw new \RuntimeException("{$mod} is an essential Apache module and cannot be disabled.");
        }
        $project->system()->exec($project->execArgv(['a2dismod', Arguments::apacheModule($mod)]));
    }

    /**
     * Through the account's services, never `service ... restart`, whose master they cannot see: a vhost change
     * leaves the handler's own configuration as it was, so its workers are replaced and running requests finish.
     * A swap that fails is logged and never keeps the webserver from loading the new vhost.
     */
    private function reloadManagedPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        try {
            $this->reloadPhpHandler($project, $phpVersion);
        } catch (PhpHandlerNotRunning) {
        } catch (\RuntimeException $e) {
            Log::warning("{$project->username()}: {$e->getMessage()}");
        }
    }

    private function confirmApacheRunning(PhpHosting $project): bool
    {
        return $this->isApacheRunning($project);
    }
}
