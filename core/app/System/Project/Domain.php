<?php

namespace App\System\Project;

use App\Exceptions\NotFoundException;
use App\Integrations\Statistics\Statistics;
use App\Integrations\Tunnels\TunnelManager;
use App\Lib\Domains\MainDomainRename;
use App\Lib\HttpAcmeChallengeStore;
use App\Lib\Project\PhpErrorLog;
use App\Lib\Ssl\CertificateChain;
use App\Lib\Ssl\CertificateFacts;
use App\Lib\Ssl\CertificateStatus;
use App\Lib\Ssl\EngineCertificate;
use App\Lib\Ssl\IssuableDomain;
use App\Lib\Ssl\Issuers;
use App\Lib\Ssl\KeptCertificate;
use App\Lib\Ssl\ProjectCertificate;
use App\Models\Domain as DomainModel;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Privileged\AccountFiles;
use App\System\Privileged\Exchange;
use App\System\Project as UserProject;
use App\System\Project\Dind\WelcomeBootstrap;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Domain implements IssuableDomain
{
    /** OpenSSL refuses a longer subject CN (RFC 5280's ub-common-name). */
    private const COMMON_NAME_MAX = 64;

    /** The organisation of the certificate the engine signs itself. */
    private const SELF_SIGNED_ORGANISATION = 'PanelAlpha';

    /** Beside the certificate files, the mark that an authority issued them through the engine. */
    private const ISSUED_MARK = 'issued';

    /** Beside a certificate file, the copy a new self-signed set is written to before it is renamed into place. */
    private const STAGED_SUFFIX = '.new';

    /** The `<home>/<domain>` folder this object's create made, removed again when that create fails. */
    private ?string $madeDomainDir = null;

    public function __construct(
        private readonly UserProject $project,
        private readonly DomainModel $model,
    ) {}

    public function model(): DomainModel
    {
        return $this->model;
    }

    public function project(): UserProject
    {
        return $this->project;
    }

    /**
     * The name keeps a certificate only when a rename kept it moments ago ({@see KeptCertificate}); any other material
     * left under the name is discarded, so a name added again later never serves a certificate it had once.
     *
     * @param  bool  $renderOnHost  A main domain rename renders the host once, after its rows are swapped
     *                              ({@see MainDomainRename}), so it puts the name there without that render.
     */
    public function create(bool $renderOnHost = true): void
    {
        VhostLock::run(fn () => $this->createLocked($renderOnHost));
    }

    private function createLocked(bool $renderOnHost): void
    {
        $carried = $this->carriesKeptCertificate();
        $this->madeDomainDir = null;
        try {
            $this->forgetAcmeChallenges();
            if (! $carried) {
                $this->replaceLeftoverCertificate();
            }

            $this->createDomainRootDir();
            $this->routeToApp();

            $this->project->createDomainConfig($this->model);
            $this->project->reloadWebserver();

            $this->hostWebserver()->addDomain($this->model, $renderOnHost);
            if ($renderOnHost) {
                $this->reloadHostWebserver();
            }
            $this->syncStatisticsConfig();
        } catch (\Exception $e) {
            $this->deleteAfterFailedCreate(keepCertificate: $carried);
            $this->removeDomainDirAfterFailedCreate();
            throw $e;
        }
    }

    /**
     * The `<home>/<domain>` folder a failed create made holds only the template it was filled from: the row and the vhost
     * are gone, so it was left as an orphan the account never asked for (a create that failed under load).
     * A folder that was there before the create, with the account's files, is kept. Best-effort, as the rest of the cleanup.
     */
    private function removeDomainDirAfterFailedCreate(): void
    {
        $dir = $this->madeDomainDir;
        $this->madeDomainDir = null;
        if ($dir === null) {
            return;
        }

        try {
            $this->system()->exec(Privileged::files()->removeTree($dir));
        } catch (\Throwable $cleanup) {
            Log::warning("Cleanup after failed domain create could not remove {$dir}: ".$cleanup->getMessage());
        }
    }

    /** A name added back without SSL takes nothing over: the edge webservers render a TLS block for any certificate on disk. */
    private function carriesKeptCertificate(): bool
    {
        return $this->model->sslEnabled()
            && KeptCertificate::isKeptFor($this->userModel(), $this->model->domain)
            && $this->hasSslCertificate();
    }

    private function replaceLeftoverCertificate(): void
    {
        if ($this->hasSslCertificate()) {
            $this->deleteCertificates();
        }
        if ($this->model->sslEnabled()) {
            $this->generateCertificate();
        }
    }

    /** A container project's new domain answers with the app, on the port its other domains are served from. */
    private function routeToApp(): void
    {
        $user = $this->userModel();
        if ($user->getTemplate() !== 'dind') {
            return;
        }
        $upstream = ProxyRule::generatedUpstreamOf($user->username);
        if ($upstream !== null) {
            ProxyRule::ensureGeneratedHttpPair($user->username, $this->model->domain, $upstream['port'], $upstream['protocol']);
        }
    }

    /**
     * Best-effort: a cleanup failure is logged so it cannot replace the error that caused it. A certificate the name
     * carried in is kept, since this create did not make it; the delete stops at the first step that fails, before the
     * certificate this create wrote, so that certificate is removed on its own.
     */
    private function deleteAfterFailedCreate(bool $keepCertificate): void
    {
        try {
            $this->delete($keepCertificate);
        } catch (\Throwable $cleanup) {
            Log::warning(
                "Cleanup after failed domain create failed for {$this->model->domain}: ".$cleanup->getMessage()
            );
            if (! $keepCertificate) {
                $this->deleteCertificatesAfterFailedCreate();
            }
        }
    }

    private function deleteCertificatesAfterFailedCreate(): void
    {
        try {
            $this->deleteCertificates();
        } catch (\Throwable $cleanup) {
            Log::warning("Cleanup after failed domain create could not remove the certificate of {$this->model->domain}: ".$cleanup->getMessage());
        }
    }

    /** A change that loaded the row before a rename or delete removed it writes nothing back for the name. */
    public function rebuild(): void
    {
        VhostLock::run(function (): void {
            if (! VhostLock::stillStored($this->model)) {
                return;
            }
            if ($this->model->sslEnabled() && ! $this->hasSslCertificate()) {
                $this->generateCertificate();
            } elseif ($this->model->sslEnabled()) {
                $this->refreshSelfSignedNames();
            }
            $this->project->rebuildDomain($this->model);
            $this->hostWebserver()->rebuildDomainConfig($this->model);
        });
    }

    /**
     * A rename renders the host once, after the rows are swapped ({@see MainDomainRename}): until then the old name is
     * taken off the host without a render, so the site is not rendered away between the two names.
     */
    public function republishOnHost(): void
    {
        $this->hostWebserver()->rebuildDomainConfig($this->model);
        $this->hostWebserver()->reload(false);
    }

    /**
     * A delete the client asked for takes the name's certificate and private key with it, so the name added again
     * starts from a certificate of its own. The engine's primary-domain switch deletes nothing.
     */
    public function deleteOnRequest(): void
    {
        $this->delete();
    }

    /**
     * @param  bool  $keepCertificate  The name keeps the certificate material it has, which a rename needs: the name may
     *                                 be added again and must keep the certificate installed on it.
     * @param  bool  $renderOnHost  A main domain rename renders the host once, after the old row is gone and the new one
     *                              is saved ({@see MainDomainRename}), so the name is taken off the host without it.
     */
    public function delete(bool $keepCertificate = false, bool $renderOnHost = true): void
    {
        VhostLock::run(fn () => $this->deleteLocked($keepCertificate, $renderOnHost));
    }

    private function deleteLocked(bool $keepCertificate, bool $renderOnHost): void
    {
        $this->forgetAcmeChallenges();
        $this->tearDownTunnel();
        $this->deleteOwnProxyRules();
        $this->forgetStatistics();
        $this->deleteFromHostWebserver($renderOnHost);

        $this->project->deleteDomainConfig($this->model->domain);
        $this->project->reloadWebserver();

        if (! $keepCertificate) {
            $this->deleteCertificates();
        }
    }

    /**
     * Challenges this name holds from before: another project's, or its own from a delete that stopped half way. First
     * on create, so the vhost is written with none of them, and first on delete, so a later step failing keeps none.
     */
    private function forgetAcmeChallenges(): void
    {
        (new HttpAcmeChallengeStore($this->system()))->deleteDomainDir($this->model->domain);
    }

    /** The vhosts are gone, so the certificate material the engine installed for this name has no reader left. */
    private function deleteCertificates(): void
    {
        $this->system()->exec(Privileged::files()->removeIfExists(...self::certificateMaterial($this->certDir(), $this->model->domain)));
    }

    /**
     * Every file the engine keeps a name's certificate in.
     *
     * @return list<string>
     */
    public static function certificateMaterial(string $certDir, string $domain): array
    {
        return array_map(
            static fn (string $ext): string => "{$certDir}/{$domain}.{$ext}",
            ['crt', 'key', 'ca', 'pem', self::ISSUED_MARK],
        );
    }

    private function tearDownTunnel(): void
    {
        try {
            TunnelManager::teardownDomain($this->userModel(), $this->model);
        } catch (\Throwable $e) {
            Log::warning(
                "Cloudflare teardown during domain delete failed for {$this->model->domain}: ".$e->getMessage()
            );
        }
    }

    /** Only this project's rules: another project's rule may name the same domain. */
    private function deleteOwnProxyRules(): void
    {
        try {
            ProxyRule::forUser($this->project->username())
                ->where('server_name', $this->model->domain)
                ->delete();
        } catch (\Throwable $e) {
            Log::warning(
                "ProxyRule cleanup during domain delete failed for {$this->model->domain}: ".$e->getMessage()
            );
        }
    }

    private function deleteFromHostWebserver(bool $renderOnHost = true): void
    {
        $this->hostWebserver()->deleteDomainConfig($this->model->domain, $renderOnHost);
        if (! config('env.KEEP_WEBSERVER_LOGS_FOR_DELETED_DOMAINS')) {
            $this->hostWebserver()->deleteDomainLogsDir($this->model->domain);
        }
        if ($renderOnHost) {
            $this->reloadHostWebserver();
        }
    }

    /** Only one missing, so a rebuild of every project costs one check per domain. */
    public function createMissingDomainRootDir(): void
    {
        $home = $this->system()->projectHomeDirPath($this->project->username());
        if (! $this->system()->filesystem()->isDir($home.$this->model->getDocumentRoot())) {
            $this->createDomainRootDir();
        }
    }

    public function createDomainRootDir(): void
    {
        [$uid, $gid] = $this->userModel()->linuxIds();

        $system = $this->system();
        $home = $system->projectHomeDirPath($this->project->username());
        $domainDir = $home.'/'.$this->model->domain;
        $domainRootDir = $home.$this->model->getDocumentRoot();

        if (! self::rootsElsewhere($home, $domainDir, $domainRootDir)) {
            $domainDirMissing = ! $system->filesystem()->isDir($domainDir);
            $this->makeAccountDir($home, $domainDir, $uid, $gid);
            if ($domainDirMissing) {
                $this->madeDomainDir = $domainDir;
            }
        }

        $documentRootMissing = ! $system->filesystem()->isDir($domainRootDir);
        $this->makeAccountDir($home, $domainRootDir, $uid, $gid);

        if ($documentRootMissing) {
            $this->fillDocumentRootFromTemplate($domainRootDir, Privileged::accountFiles($uid, $gid));
        }
    }

    /**
     * A main domain renamed keeps its old document root, as 1.x did, so the new name gets no empty folder of its own.
     */
    private static function rootsElsewhere(string $home, string $domainDir, string $domainRootDir): bool
    {
        $entry = HomeEntry::under($home, substr($domainRootDir, strlen($home)));

        return $entry !== null && $entry !== $domainDir;
    }

    /**
     * Root makes only the entry in the root-owned home and the account the rest, so a planted link reaches only its files.
     */
    private function makeAccountDir(string $home, string $dir, int $uid, int $gid): void
    {
        $entry = HomeEntry::under($home, substr($dir, strlen($home)));
        if ($entry === null) {
            return;
        }
        $this->system()->exec(Privileged::scripts()->makeHomeEntry($entry, '0755', $uid.':'.$gid));
        $this->system()->exec(Privileged::accountFiles($uid, $gid)->makeDirectories($dir));
    }

    private function fillDocumentRootFromTemplate(string $domainRootDir, AccountFiles $account): void
    {
        $templateVars = [
            'user' => $this->userModel()->username,
            'domain' => $this->model->domain,
            'welcome' => WelcomeBootstrap::html(),
        ];
        $this->system()->filesystem()->makeDirFromTemplateAsAccount(
            $account,
            $domainRootDir,
            $this->documentRootTemplateDir(),
            $templateVars,
        );
        $this->system()->exec($account->changeModeRecursively('ugo-rwx,u+rwX,go+rX', $domainRootDir));
    }

    /** The welcome page while a container project waits for its files, else the template's `public_html` or the default site. */
    private function documentRootTemplateDir(): string
    {
        $system = $this->system();
        if (WelcomeBootstrap::waitsForFiles($this->userModel())) {
            return $system->templatesDirPath().'/user-home/welcome-site';
        }
        $template = $this->userModel()->getTemplate() ?? 'default';
        $templateDir = $system->projectDomainTemplateDirPath($template).'/public_html';
        if (! $system->filesystem()->isDir($templateDir)) {
            $templateDir = $system->templatesDirPath().'/user-home/default-site';
        }

        return $templateDir;
    }

    public function generateCertificate(): void
    {
        if ($this->model->domain == Setting::get('vhost-default-ip-domain')) {
            $this->copyEngineCertificate();

            return;
        }

        $covering = (new EngineCertificate)->covering($this->model->domain);
        if ($covering !== null) {
            $this->putCertificate($covering['certificate'], $covering['key']);

            return;
        }

        Issuers::issueFor($this);
    }

    /**
     * Replaces whatever certificate this domain carries with the one a new domain gets, and forgets the ACME
     * challenge state of the old one. Overwritten, not removed first, so a failure leaves the site its certificate.
     */
    public function resetCertificate(): void
    {
        $this->generateCertificate();
        $hadChallenges = (new HttpAcmeChallengeStore($this->system()))->enabled($this->model->domain);
        $this->forgetAcmeChallenges();
        if ($hadChallenges) {
            $this->rebuildVhostWithoutChallenges();
        }

        $this->project->reloadWebserver();
        $this->reloadHostWebserver();
    }

    /**
     * The host vhost serves the challenge directory only while it holds a token; rendered again, the alias goes. The
     * certificate is already reset, so a failure is logged and the stale alias waits for the next render.
     */
    private function rebuildVhostWithoutChallenges(): void
    {
        try {
            $this->hostWebserver()->rebuildDomainConfig($this->model);
        } catch (\Throwable $e) {
            Log::warning("Rendering the vhost of {$this->model->domain} again after its ACME challenges were forgotten failed: ".$e->getMessage());
        }
    }

    /** The domain that answers for the server's bare IP serves the engine's own certificate. */
    private function copyEngineCertificate(): void
    {
        $system = $this->system();
        $engineDir = $system->engineDirPath();
        $serverCertFile = $engineDir.'/crt/server.cert';
        $serverKeyFile = $engineDir.'/crt/server.key';

        $certDir = $this->certDir();
        $certFile = $this->certFile('crt');
        $caFile = $this->certFile('ca');
        $pemFile = $this->certFile('pem');
        $keyFile = $this->certFile('key');

        $system->exec(Privileged::files()->makeDirectories($certDir));
        $system->exec(Privileged::files()->copy($serverCertFile, $certFile));
        $system->exec(Privileged::files()->copy($serverCertFile, $caFile));
        $system->exec(Privileged::files()->copy($serverCertFile, $pemFile));
        $system->exec(Privileged::files()->copy($serverKeyFile, $keyFile));
        $system->exec(Privileged::files()->changeMode('600', $keyFile));
        $system->exec(Privileged::files()->changeMode('a+r', $certFile, $caFile, $pemFile));
        $system->exec(Privileged::files()->changeOwnerRecursively('www-data:www-data', $certDir));
    }

    /**
     * The set is made beside the live files and renamed over them, the `.crt` last: a reader that finds the `.crt`
     * finds a whole, readable set, never a leaf that is still private or whose chain is still being copied.
     *
     * Under the vhost lock, as every write of the files a vhost names: the staged names are fixed, so two runs for one
     * name at once renamed each other's files away (`chmod: cannot access '….crt.new'`) or left one run's key beside
     * the other's certificate, and `nginx -t` then refused every change on the host (`key values mismatch`).
     */
    public function generateSelfSignedCertificate(): void
    {
        VhostLock::run(fn () => $this->generateSelfSignedCertificateLocked());
    }

    private function generateSelfSignedCertificateLocked(): void
    {
        $system = $this->system();
        $staged = [];
        foreach (['crt', 'key', 'ca', 'pem'] as $ext) {
            $staged[$ext] = $this->certFile($ext).self::STAGED_SUFFIX;
        }

        $system->exec(Privileged::files()->makeDirectories($this->certDir()));
        try {
            $system->exec($this->selfSignCommand($staged['key'], $staged['crt']));
            $system->exec(Privileged::files()->changeMode('600', $staged['crt']));
            $system->exec(Privileged::files()->copy($staged['crt'], $staged['ca']));
            $system->exec(Privileged::files()->copy($staged['crt'], $staged['pem']));
            $system->exec(Privileged::files()->changeMode('a+r', $staged['crt'], $staged['ca'], $staged['pem']));
            foreach (['key', 'ca', 'pem', 'crt'] as $ext) {
                $system->exec(Privileged::files()->rename($staged[$ext], $this->certFile($ext)));
            }
        } catch (\Throwable $e) {
            try {
                $system->exec(Privileged::files()->removeIfExists(...array_values($staged)));
            } catch (\Throwable $cleanup) {
                Log::warning("Could not remove the staged certificate of {$this->model->domain}: ".$cleanup->getMessage());
            }

            throw $e;
        }
    }

    /**
     * The name and its aliases are in subjectAltName, which clients match and which has no length limit; the name is
     * the CN too only when it fits there.
     *
     * @return list<string>
     */
    private function selfSignCommand(string $keyFile, string $certFile): array
    {
        return Privileged::account()->selfSignedCertificate($keyFile, $certFile, $this->selfSignSubject(), ...$this->selfSignedNames());
    }

    /**
     * The domain first, then its aliases, as the vhost answers to them.
     *
     * @return list<string>
     */
    private function selfSignedNames(): array
    {
        $names = [$this->model->domain];
        foreach ($this->model->getAliases() as $alias) {
            $alias = strtolower(rtrim(trim((string) $alias), '.'));
            if ($alias !== '' && ! in_array($alias, $names, true)) {
                $names[] = $alias;
            }
        }

        return $names;
    }

    /**
     * The engine's own self-signed certificate follows the aliases, which are added after it was made; a certificate
     * an authority issued or somebody installed is never replaced here.
     */
    private function refreshSelfSignedNames(): void
    {
        if ($this->model->domain == Setting::get('vhost-default-ip-domain')
            || $this->fileExists($this->certFile(self::ISSUED_MARK))) {
            return;
        }
        $info = $this->getSslCertificateInfo();
        if (! $this->isSelfSignedByTheEngine($info) || $this->isTheServersCertificate((string) $info['certificate'])) {
            return;
        }
        $held = array_map(static fn (mixed $name): string => strtolower(rtrim((string) $name, '.')), (array) ($info['domains'] ?? []));
        $wanted = $this->selfSignedNames();
        sort($held);
        sort($wanted);
        if (array_values(array_unique($held)) === $wanted) {
            return;
        }

        $this->generateSelfSignedCertificate();
    }

    private function selfSignSubject(): string
    {
        $subject = '/C=US/ST=California/O='.self::SELF_SIGNED_ORGANISATION.'/OU=Org';
        $name = $this->model->domain;

        return strlen($name) <= self::COMMON_NAME_MAX ? $subject.'/CN='.$name : $subject;
    }

    public function hasSslCertificate(): bool
    {
        if ($this->fileExists($this->certFile('crt'))) {
            return true;
        }

        $this->normalizeCertFileNames($this->certDir());

        return $this->fileExists($this->certFile('crt'));
    }

    /**
     * Whether the two files an nginx TLS block loads are on disk. A vhost naming
     * a missing one fails `nginx -t`, and with it every reload on the host.
     */
    public function hasServableCertificate(): bool
    {
        foreach (['pem', 'key'] as $ext) {
            if (! $this->fileExists($this->certFile($ext))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the vhost can name a certificate, self-signing one when it has none.
     *
     * Asked again under the vhost lock: another worker may have just written the set, and a second self-sign beside it
     * would leave one run's key next to the other's certificate.
     */
    public function ensureServableCertificate(): bool
    {
        if ($this->hasServableCertificate()) {
            return true;
        }
        $this->normalizeCertFileNames($this->certDir());
        if ($this->hasServableCertificate()) {
            return true;
        }
        if (! is_dir($this->projectDirPath())) {
            return false;
        }

        return VhostLock::run(function (): bool {
            if ($this->hasServableCertificate()) {
                return true;
            }
            try {
                $this->generateSelfSignedCertificate();
            } catch (\Throwable $e) {
                Log::warning(
                    "Could not self-sign a certificate for {$this->model->domain}: ".$e->getMessage()
                );
            }

            return $this->hasServableCertificate();
        });
    }

    /**
     * The installed certificate as the API reports it; null with none, or with a `.crt` the engine cannot read yet.
     *
     * @return array<string, mixed>|null
     */
    public function installedCertificateInfo(): ?array
    {
        if (! $this->hasSslCertificate()) {
            return null;
        }

        try {
            return $this->getSslCertificateInfo();
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * A `.ca` that is not there or not readable yet reads as no bundle: the facts come from the leaf. `domain` tells the
     * certificates of a project's list apart, as the SslCert schema says.
     *
     * @return array<string, mixed>
     *
     * @throws NotFoundException while the `.crt` is not there or not readable yet
     */
    public function getSslCertificateInfo(): array
    {
        $cert = $this->readCertFile('crt')
            ?? throw new NotFoundException("The certificate of {$this->model->domain} cannot be read yet.");
        $ca = $this->readCertFile('ca') ?? '';

        $facts = CertificateFacts::fromPem($cert, $ca) ?? [
            'common_name' => '',
            'issuer_name' => 'Unknown',
            'issuer_common_name' => '',
            'not_before' => null,
            'not_after' => null,
            'domains' => [],
            'chain_trusted' => null,
        ];

        // A `.ca` that only repeats the leaf is no bundle anybody supplied ({@see putCertificate()}).
        return ['domain' => $this->model->domain, 'certificate' => $cert, 'cabundle' => trim($ca) === trim($cert) ? '' : $ca]
            + $facts
            + CertificateStatus::of($facts, $this->model->domain)
            + ['uncovered_aliases' => $this->uncoveredAliases($facts['domains'])];
    }

    /**
     * The aliases the vhost also serves on this certificate (the panel adds `www.` itself) that it does not name:
     * their visitors got a hostname mismatch while the domain read as covered. They are reported, not refused, as a
     * certificate for the apex alone can be what the operator meant to install.
     *
     * @param  mixed  $names  the certificate's names
     * @return list<string>
     */
    private function uncoveredAliases(mixed $names): array
    {
        $uncovered = [];
        foreach ($this->model->getAliases() as $alias) {
            if ($alias !== '' && ! CertificateStatus::covers($names, $alias)) {
                $uncovered[] = $alias;
            }
        }

        return $uncovered;
    }

    /**
     * With no CA bundle the `.ca` file holds the leaf, as Apache's SSLCertificateChainFile needs a file, but the `.pem`
     * nginx serves holds it once: leaf and leaf again is a chain no client asked for. A bundle that only repeats the
     * leaf counts as no bundle.
     */
    public function putCertificate(string $cert, string $key, string $ca = ''): void
    {
        VhostLock::run(fn () => $this->putCertificateLocked($cert, $key, $ca));
    }

    /** One file at a time, so under the lock a self-sign of the same name takes too ({@see generateSelfSignedCertificate()}). */
    private function putCertificateLocked(string $cert, string $key, string $ca): void
    {
        $chain = trim($cert).PHP_EOL;
        if (trim($ca) === '' || preg_replace('/\s+/', '', $ca) === preg_replace('/\s+/', '', $cert)) {
            $ca = $cert;
        } else {
            $chain .= trim($ca).PHP_EOL;
        }

        $certFile = $this->certFile('crt');
        $keyFile = $this->certFile('key');
        $caFile = $this->certFile('ca');
        $pemFile = $this->certFile('pem');

        $system = $this->system();
        $system->exec(Privileged::files()->makeDirectories($this->certDir()));

        $this->installCertFile(trim($cert).PHP_EOL, $certFile);
        $this->installCertFile(trim($key).PHP_EOL, $keyFile);
        $this->installCertFile(trim($ca).PHP_EOL, $caFile);
        $this->installCertFile($chain, $pemFile);
        $system->exec(Privileged::files()->changeMode('a+r', $certFile, $caFile, $pemFile));
        $system->exec(Privileged::files()->changeMode('600', $keyFile));
    }

    /** What an authority issued through the engine, marked so a removal of an installed certificate leaves it alone. */
    public function putIssuedCertificate(string $cert, string $key, string $ca = ''): void
    {
        $this->putCertificate($cert, $key, $ca);
        $this->installCertFile(self::ISSUED_MARK.PHP_EOL, $this->certFile(self::ISSUED_MARK));
    }

    /**
     * The certificate files as they are now, null for one that is not there: what {@see restoreCertificateSnapshot()}
     * puts back when the webserver refuses a certificate that replaced them.
     *
     * @return array<string, ?string> contents by extension
     */
    public function certificateSnapshot(): array
    {
        $files = [];
        foreach (['crt', 'key', 'ca', 'pem', self::ISSUED_MARK] as $ext) {
            $path = $this->certFile($ext);
            $files[$ext] = $this->fileExists($path) ? $this->system()->exec(Privileged::files()->read($path)) : null;
        }

        return $files;
    }

    /**
     * Puts back what {@see certificateSnapshot()} read. The vhost of this domain names these files, so a certificate the
     * webserver cannot load, left in place, fails `nginx -t` for every site on the host and not only this one.
     *
     * @param  array<string, ?string>  $files
     */
    public function restoreCertificateSnapshot(array $files): void
    {
        $system = $this->system();
        foreach ($files as $ext => $contents) {
            $path = $this->certFile($ext);
            if ($contents === null) {
                $system->exec(Privileged::files()->removeIfExists($path));

                continue;
            }
            $this->installCertFile($contents, $path);
            $system->exec(Privileged::files()->changeMode($ext === 'key' ? '600' : 'a+r', $path));
        }
        $this->reloadProjectAfterRestore();
        ProjectCertificate::remember($this->userModel());
    }

    /**
     * The project's own webserver may already have loaded the refused certificate before the host refused it. A failure
     * is logged: the caller answers the refusal either way.
     */
    private function reloadProjectAfterRestore(): void
    {
        try {
            $this->project->reloadWebserver();
        } catch (\Throwable $e) {
            Log::warning("Reloading the project webserver after putting back the certificate of {$this->model->domain} failed: ".$e->getMessage());
        }
    }

    /**
     * A certificate somebody installed: the engine's issued mark goes, as the engine did not make it. Its chain is served
     * in signing order, however the bundle was sent ({@see CertificateChain}). A container project's `details.ssl`
     * is refreshed to it.
     */
    public function installCertificate(string $cert, string $key, string $ca = ''): void
    {
        ['cert' => $cert, 'ca' => $ca] = CertificateChain::inSigningOrder($cert, $ca);
        $this->putCertificate($cert, $key, $ca);
        $this->system()->exec(Privileged::files()->removeIfExists($this->certFile(self::ISSUED_MARK)));
        $this->rememberInstalledFingerprint($cert);
        ProjectCertificate::remember($this->userModel());
    }

    /**
     * A self-signed certificate that names PanelAlpha as its issuer, once installed, is the user's own and not the
     * engine's: a removal takes it away and an alias change does not sign a new one over it.
     */
    private function rememberInstalledFingerprint(string $cert): void
    {
        if ($this->model->exists) {
            $this->model->setDetails(['installed_certificate_sha256' => self::fingerprint($cert)]);
            $this->model->save();
        }
    }

    private static function fingerprint(string $certificate): string
    {
        return hash('sha256', trim($certificate));
    }

    /**
     * Whether the name is on a certificate the engine made: one an authority issued through it, one it signed itself,
     * or the server's own that covers the name. Anything else was installed.
     */
    public function carriesEngineCertificate(): bool
    {
        if (! $this->hasSslCertificate()) {
            return false;
        }
        if ($this->fileExists($this->certFile(self::ISSUED_MARK))) {
            return true;
        }
        $info = $this->getSslCertificateInfo();

        return $this->isSelfSignedByTheEngine($info) || $this->isTheServersCertificate((string) $info['certificate']);
    }

    /** Whether the name still carries the certificate the engine signed itself, which nobody chose over a trusted one. */
    public function carriesSelfSignedCertificate(): bool
    {
        if (! $this->hasSslCertificate() || $this->fileExists($this->certFile(self::ISSUED_MARK))) {
            return false;
        }

        return $this->isSelfSignedByTheEngine($this->getSslCertificateInfo());
    }

    /** `custom` (installed), `issued` (by an authority through the engine), `engine` (self-signed or the server's) or `none`. */
    public function certificateKind(): string
    {
        if (! $this->hasSslCertificate()) {
            return 'none';
        }
        if ($this->fileExists($this->certFile(self::ISSUED_MARK))) {
            return 'issued';
        }

        return $this->carriesEngineCertificate() ? 'engine' : 'custom';
    }

    /**
     * The certificate's files as root reads them, the private key included.
     *
     * @return array<string, string> extension => contents
     */
    public function certificateFiles(): array
    {
        $files = [];
        foreach (['crt', 'key', 'ca', 'pem'] as $ext) {
            $path = $this->certFile($ext);
            if ($this->fileExists($path)) {
                $files[$ext] = $this->system()->exec(Privileged::files()->read($path));
            }
        }

        return $files;
    }

    /** @param  array<string, mixed>  $info  what {@see getSslCertificateInfo()} answers */
    private function isSelfSignedByTheEngine(array $info): bool
    {
        $installed = $this->model->getDetails()['installed_certificate_sha256'] ?? null;

        return ($info['self_signed'] ?? false) === true && ($info['issuer_name'] ?? null) === self::SELF_SIGNED_ORGANISATION
            && ! ($installed !== null && hash_equals($installed, self::fingerprint((string) ($info['certificate'] ?? ''))));
    }

    private function isTheServersCertificate(string $certificate): bool
    {
        $covering = (new EngineCertificate)->covering($this->model->domain);

        return $covering !== null && trim($covering['certificate']) === trim($certificate);
    }

    /** Stages the contents in a temp file the engine can write, then copies it in as root. */
    private function installCertFile(string $contents, string $target): void
    {
        $tmpFile = Exchange::fileHolding('tmp_', $contents);
        try {
            $this->system()->exec(Privileged::files()->copy($tmpFile, $target));
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @return array<array{file: string, path: string, mtime: int, size: int}>
     */
    public function listLogFiles(): array
    {
        $logsDir = $this->hostLogsDir($this->system()->webserver()->getCurrentWebserver());

        $files = [];
        foreach (self::logFileNames($logsDir) as $fileName) {
            $files[] = self::logFileEntry($fileName, "{$logsDir}/{$fileName}");
        }

        return $files;
    }

    /**
     * Host webserver logs (nginx-proxy ones listed twice, the second as `nginx_*`)
     * and the project's Apache logs, newest first.
     *
     * @return array<array{file: string, path: string, mtime: int, size: int}>
     */
    public function listWebserverLogFiles(): array
    {
        $files = array_merge($this->hostWebserverLogFiles(), $this->apacheLogFiles(), $this->phpErrorLogFiles());

        usort($files, function (array $a, array $b): int {
            return (int) $b['mtime'] - (int) $a['mtime'];
        });

        return $files;
    }

    /**
     * The PHP handlers write one error log for the whole project; it is offered beside the webserver logs so the
     * existing download serves it, with its rotations, as the rotated access and error logs are.
     *
     * @return list<array{file: string, path: string, mtime: int, size: int}>
     */
    private function phpErrorLogFiles(): array
    {
        return PhpErrorLog::files($this->projectDirPath().'/log/php', $this->userModel()->getUid());
    }

    /**
     * @return list<array{file: string, path: string, mtime: int, size: int}>
     */
    private function hostWebserverLogFiles(): array
    {
        $webserver = $this->system()->webserver()->getCurrentWebserver();
        $logsDir = $this->hostLogsDir($webserver);

        $files = [];
        foreach (self::logFileNames($logsDir) as $fileName) {
            $files[] = self::logFileEntry($fileName, "{$logsDir}/{$fileName}");
            if ($webserver == 'nginx-proxy') {
                $files[] = self::logFileEntry('nginx_'.$fileName, "{$logsDir}/{$fileName}");
            }
        }

        return $files;
    }

    /**
     * @return list<array{file: string, path: string, mtime: int, size: int}>
     */
    private function apacheLogFiles(): array
    {
        $apacheLogsDir = $this->projectDirPath().'/log/apache2';

        $files = [];
        foreach (self::logFileNames($apacheLogsDir) as $fileName) {
            $files[] = self::logFileEntry('apache_'.$fileName, "{$apacheLogsDir}/{$fileName}");
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function logFileNames(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $fileNames = [];
        foreach (scandir($dir) as $file) {
            if (Str::startsWith($file, ['access', 'error'])) {
                $fileNames[] = $file;
            }
        }

        return $fileNames;
    }

    /**
     * @return array{file: string, path: string, mtime: int, size: int}
     */
    private static function logFileEntry(string $label, string $path): array
    {
        return [
            'file' => $label,
            'path' => $path,
            'mtime' => filemtime($path),
            'size' => filesize($path),
        ];
    }

    public function createFromTemplate(): void
    {
        $domainName = $this->model->domain;

        $templateVars = [
            'user' => $this->userModel()->username,
            'domain' => $domainName,
            'php_version' => $this->model->getPhpVersion(),
        ];
        if ($this->model->sslEnabled()) {
            $templateVars += self::apacheSslTemplateVars($domainName);
        }

        $templatesDir = $this->system()->templatesDirPath();

        $this->createDomainRootDir();

        $templateVars['relative_document_root'] = $this->model->getDocumentRoot();
        $domainConfigFile = "{$this->projectDirPath()}/apache-sites/{$domainName}.conf";
        $templateConfigFile = "{$templatesDir}/virtualHost-apache-user.blade.php";
        $this->system()->filesystem()->makeFileFromTemplate($domainConfigFile, $templateConfigFile, $templateVars);
    }

    public function deleteApacheConfig(): void
    {
        $domainConfigFile = "{$this->projectDirPath()}/apache-sites/{$this->model->domain}.conf";
        $this->system()->exec(Privileged::files()->remove($domainConfigFile));
    }

    public function deleteNginxConfig(): void
    {
        $domainName = $this->model->domain;
        $nginxProxy = new NginxProxy($this->system());
        if ($nginxProxy->domainConfigExists($domainName)) {
            $nginxProxy->deleteDomainConfig($domainName);
        }
    }

    public function publishCertificateToHostWebserver(): void
    {
        $this->hostWebserver()->publishCertificate($this->model);
    }

    /**
     * Paths of the certificate as the project's Apache container mounts them.
     *
     * @return array{ssl_enabled: true, ssl_cert_file: string, ssl_cert_key_file: string, ssl_cert_ca_file: string}
     */
    private static function apacheSslTemplateVars(string $domainName): array
    {
        $certDir = '/etc/apache2/ssl-certs';

        return [
            'ssl_enabled' => true,
            'ssl_cert_file' => "{$certDir}/{$domainName}.crt",
            'ssl_cert_key_file' => "{$certDir}/{$domainName}.key",
            'ssl_cert_ca_file' => "{$certDir}/{$domainName}.ca",
        ];
    }

    private function projectDirPath(): string
    {
        return $this->system()->projectDirPath($this->project->username());
    }

    private function certDir(): string
    {
        return "{$this->projectDirPath()}/ssl-certs";
    }

    private function certFile(string $ext): string
    {
        return "{$this->certDir()}/{$this->model->domain}.{$ext}";
    }

    /** Null for a file that is missing, empty or not readable by the engine: root writes a set one file at a time. */
    private function readCertFile(string $ext): ?string
    {
        $contents = @file_get_contents($this->certFile($ext));

        return is_string($contents) && trim($contents) !== '' ? $contents : null;
    }

    private function fileExists(string $path): bool
    {
        return $this->system()->runProcess(['test', '-e', $path])->getExitCode() === 0;
    }

    /** Renames cert files stored under a differently-cased domain to the name the vhost loads. */
    private function normalizeCertFileNames(string $certDir): void
    {
        foreach (['.crt', '.key', '.ca', '.pem'] as $ext) {
            $this->normalizeCertFileName($certDir, $this->model->domain.$ext);
        }
    }

    /** Best-effort: a failed rename leaves the file where it was. */
    private function normalizeCertFileName(string $certDir, string $fileName): void
    {
        $expected = "{$certDir}/{$fileName}";
        if ($this->fileExists($expected)) {
            return;
        }

        $process = $this->system()->runProcess(Privileged::files()->findInDirectoryIgnoringCase($certDir, $fileName));
        if ($process->getExitCode() !== 0) {
            return;
        }

        $found = trim($process->getOutput());
        if ($found === '' || $found === $expected) {
            return;
        }

        try {
            $this->system()->exec(Privileged::files()->move($found, $expected));
        } catch (\Exception) {
        }
    }

    private function syncStatisticsConfig(): void
    {
        try {
            $this->statistics()->configureDomain(
                $this->model->domain,
                $this->model->getAliases(),
                $this->hostAccessLogDirectory(),
            );
        } catch (\Throwable $e) {
            Log::warning(
                "Statistics configure failed for {$this->model->domain}: ".$e->getMessage()
            );
        }
    }

    private function forgetStatistics(): void
    {
        try {
            $this->statistics()->forgetDomain($this->model->domain);
        } catch (\Throwable $e) {
            Log::warning(
                "Statistics cleanup during domain delete failed for {$this->model->domain}: ".$e->getMessage()
            );
        }
    }

    private function statistics(): Statistics
    {
        return app(Statistics::class);
    }

    private function hostAccessLogDirectory(): string
    {
        return $this->hostLogsDir($this->system()->webserver()->getCurrentWebserver());
    }

    private function hostLogsDir(string $webserver): string
    {
        return $this->system()->engineDirPath()."/webserver-logs/{$webserver}/{$this->model->domain}";
    }

    /**
     * The webserver facade, not the front's driver alone: a domain's render, delete and reload reach the proxy server
     * and, while one runs, the shared PHP webserver that serves its PHP site.
     */
    private function hostWebserver(): Webserver
    {
        return $this->system()->webserver();
    }

    /**
     * The vhost is already on disk when this is called, so a webserver that is down loads it when it comes
     * back: deferring keeps a deploy, a delete or a certificate reset from failing just because the proxy is
     * restarting or stopped ({@see System::reloadWebserver()}).
     */
    private function reloadHostWebserver(): void
    {
        $this->system()->reloadWebserver();
    }

    private function system(): System
    {
        return $this->project->system();
    }

    private function userModel(): ModelsUser
    {
        return $this->project->userModel();
    }
}
