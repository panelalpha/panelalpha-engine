<?php

namespace App\Http\Controllers\User;

use App\Exceptions\AliasUnavailableException;
use App\Exceptions\DockerErrorException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Exceptions\WebserverConfigRejectedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DomainInstallSslCertRequest;
use App\Http\Requests\DomainMailDnsRequest;
use App\Http\Requests\DomainRequestSslCertRequest;
use App\Http\Requests\DomainStoreRequest;
use App\Http\Requests\DomainUpdateRequest;
use App\Http\Resources\DomainCollection;
use App\Http\Resources\DomainResource;
use App\Http\Resources\SslCertificateCollection;
use App\Http\Resources\SslCertificateResource;
use App\Http\Resources\TaskResource;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Domains\DomainAddressChange;
use App\Lib\Domains\DomainProxying;
use App\Lib\Domains\DomainSetLock;
use App\Lib\Domains\HttpsPorts;
use App\Lib\Domains\HttpsPortsChange;
use App\Lib\Domains\NewDomain;
use App\Lib\Domains\RedirectTarget;
use App\Lib\Limits\CreateLock;
use App\Lib\Mail\MailDnsRecords;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Ssl\CertificateOrderLock;
use App\Lib\Ssl\ProjectCertificate;
use App\Lib\Ssl\SslCheck;
use App\Models\Domain;
use App\Models\Ipv4NatMap;
use App\Models\Setting;
use App\Models\Task;
use App\Models\Tunnel;
use App\Models\User;
use App\OpenApi\ApiDefinitions;
use App\Rules\DomainName;
use App\System;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class DomainController extends Controller
{
    /** One redirect or alias change on the engine at a time, so the loop check sees every redirect saved before it. */
    private const REDIRECTS_LOCK = 'domain-redirects';

    #[OA\Get(
        path: '/projects/{username}/domains',
        summary: 'List domains of a project',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of domains', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Domain'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return DomainCollection
     */
    public function index($username, Request $request)
    {
        $user = $this->projectOr404($username);

        $domains = $user->domains;

        return new DomainCollection($domains);
    }

    #[OA\Get(
        path: '/projects/{username}/domains/installed-ssl-certs',
        summary: 'List installed SSL certificates for the domains of a project',
        security: [['bearerAuth' => []]],
        tags: ['SSL Certificates'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of SSL certs', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/SslCert'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return SslCertificateCollection
     */
    public function indexInstalledSslCerts($username)
    {
        $user = $this->projectOr404($username);

        $domains = $user->domains;
        $certs = [];
        foreach ($domains as $domain) {
            $cert = $domain->projectDomain()->installedCertificateInfo();
            if ($cert !== null) {
                $certs[] = $cert;
            }
        }

        return new SslCertificateCollection($certs);
    }

    #[OA\Get(
        path: '/projects/{username}/domains/{domain}/installed-ssl-cert',
        summary: 'Get installed SSL cert for a domain',
        security: [['bearerAuth' => []]],
        tags: ['SSL Certificates'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'SSL cert details', content: new OA\JsonContent(ref: '#/components/schemas/SslCert')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $domain
     * @return SslCertificateResource
     */
    public function installedSslCert($username, $domain)
    {
        $user = $this->projectOr404($username);

        $domain = $this->domainOr404($user, $domain);
        $cert = $domain->projectDomain()->installedCertificateInfo();
        if ($cert === null) {
            abort(new JsonResponse([
                'message' => 'SSL certificate not found',
            ], 404));
        }

        return new SslCertificateResource($cert);
    }

    #[OA\Get(
        path: '/projects/{username}/domains/{domain}/ssl-check',
        summary: 'Check the certificate a domain really serves',
        description: 'Connects to the domain over TLS on its main HTTPS port (`https_port`, 443 unless the domain set others), with the domain as SNI, and reads the certificate it presents: once at the address its DNS gives (public, what a visitor gets) and once at the address this project\'s webserver listens on (engine, what this host serves). status is the public verdict: trusted, self_signed, untrusted_issuer, expired, not_yet_valid, domain_mismatch or unreadable, else not_resolving, refused_address or unreachable; ssl_disabled for a domain added without SSL, which is not probed. Only a few checks run at once on the engine; one more answers 429 with Retry-After. engine.serves_installed is false when the webserver serves something other than the installed certificate, for example after a renewal it has not reloaded.',
        security: [['bearerAuth' => []]],
        tags: ['SSL Certificates'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'What the domain serves', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/SslCheck')],
            )),
            new OA\Response(response: 404, description: 'Project or domain not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 429, description: 'As many checks as the engine runs at once are already running; try again after Retry-After', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function sslCheck(string $username, string $domain): JsonResponse
    {
        $user = $this->projectOr404($username);

        $model = $this->domainOr404($user, $domain);

        return new JsonResponse(['data' => (new SslCheck)->forDomain($model)]);
    }

    #[OA\Get(
        path: '/projects/{username}/domains/{domain}',
        summary: 'Get a domain',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Domain details', content: new OA\JsonContent(ref: '#/components/schemas/Domain')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $domain
     * @return DomainResource
     */
    public function show($username, $domain)
    {
        $user = $this->projectOr404($username);

        $domain = $this->domainOr404($user, $domain);

        return new DomainResource($domain);
    }

    #[OA\Get(
        path: '/projects/{username}/domains/{domain}/mail-dns',
        summary: 'List and check the mail DNS records of a domain',
        description: 'The SPF, DKIM, DMARC and MX records mail sent from this domain through this host needs. '
            .'With check=1 each record is looked up and gets a status: ok, missing, wrong or unknown. '
            .'The engine does not sign mail; DKIM comes from a relay, whose selector dkim_selector checks.',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, description: 'A domain of the project, or an alias of one.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'check', in: 'query', required: false, description: 'Look the records up in DNS.', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'dkim_selector', in: 'query', required: false, description: 'The DKIM selector the relay signs with, to check its key.', schema: new OA\Schema(maxLength: 63, type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Mail DNS records', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project or domain not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function mailDns(string $username, string $domain, DomainMailDnsRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);

        $name = $this->mailDomainOr404($user, $domain);

        return new JsonResponse([
            'data' => $this->mailDnsRecords($name, $request->dkimSelector(), $request->checked()),
        ]);
    }

    /**
     * The mail DNS records the domain needs for the configured relay, or, with $check, what DNS holds against them.
     *
     * @return array<string, mixed>
     */
    private function mailDnsRecords(string $domain, ?string $selector, bool $check): array
    {
        $exim = Setting::getEximConfig();
        $relay = MailDnsRecords::relay($exim['smarthost_provider']);
        $sending = MailDnsRecords::sendingDomain($domain);
        $natMap = Ipv4NatMap::getLocalToPublicMap();
        $ips = $relay === ''
            ? MailDnsRecords::hostAddresses(Setting::get('default_ipv4'), Setting::get('default_ipv6'), $natMap)
            : [];

        $records = MailDnsRecords::usingDns();

        return [
            'domain' => $domain,
            'sending_domain' => $sending,
            'relay' => $relay !== '' ? $relay : 'direct',
            'checked' => $check,
            'records' => $check
                ? $records->check($sending, $relay, $ips, $selector,
                    MailDnsRecords::ownAddresses(Setting::get('default_ipv4'), Setting::get('default_ipv6'), $natMap))
                : $records->expected($sending, $relay, $ips, $selector),
        ];
    }

    #[OA\Post(
        path: '/projects/{username}/domains',
        summary: 'Add a domain to a project',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['domain', 'type'],
            properties: [
                new OA\Property(property: 'domain', type: 'string', example: 'extra.example.com'),
                new OA\Property(property: 'type', type: 'string', example: 'addon', enum: ['addon', 'subdomain']),
                new OA\Property(property: 'parent_domain', type: 'string', nullable: true),
                new OA\Property(property: 'no_ssl', type: 'boolean', example: false),
                new OA\Property(property: 'aliases', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Domain created', content: new OA\JsonContent(ref: '#/components/schemas/Domain')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The project is being deleted, another domain is being added, or the PHP webserver is being switched (problems[].code webserver_switching; nothing was written, try again once it has ended)', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error; on domain: domain_proxy_zone for a name under panelalpha.online', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return DomainResource
     */
    public function store($username, DomainStoreRequest $request)
    {
        $user = $this->projectOr404($username);

        /**
         * @var array{
         *   domain: string,
         *   parent_domain?: ?string,
         *   type: string,
         *   no_ssl?: ?bool,
         *   aliases?: ?array<string>
         * }
         */
        $params = $request->validated();

        [$params['domain'], $params['aliases']] = NewDomain::withoutWww($params['domain'], $params['aliases'] ?? []);

        $this->refuseWorker($user);
        $this->refuseOverLimit($user, $params['type']);
        $this->refusePanelAddress($user, $params['domain'], $params['aliases']);
        $this->refuseNameProblem($params['domain'], $params['aliases']);
        $this->refuseClaimProblem($user, $params['domain'], $params['aliases']);
        $this->refuseProxyZone($params['domain'], $params['aliases']);
        $this->refuseZoneProblem($user, $params['domain'], $params['aliases']);

        try {
            /** @var Domain */
            $domain = DomainSetLock::hold($user, fn (): Domain => $this->insertAndCreateOnHost($user, $params));
        } catch (\Throwable $e) {
            self::refuseIfDeleted($user, $e);
            throw $e;
        }

        self::syncAccount($user, $domain);

        return new DomainResource($domain);
    }

    #[OA\Put(
        path: '/projects/{username}/domains/{domain}',
        summary: 'Update a domain',
        description: 'An addon domain becomes the project\'s main domain with `main: true`: the old main domain stays as an addon '
            .'until it is deleted, and each domain keeps its own document root. A subdomain is refused '
            .'(`main_domain_switch_not_addon`). `https_ports` lists the ports the domain answers HTTPS on (443 by default) '
            .'and `https_port` is the one the project\'s public URL names; a port other than 443 needs the operator\'s permission. When the '
            .'public URL changes, the project is redeployed so its app is told the new one: `redeploy_task` is that task.',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'document_root', type: 'string'),
                new OA\Property(property: 'redirect_enabled', type: 'boolean'),
                new OA\Property(property: 'redirect_url', type: 'string', nullable: true),
                new OA\Property(property: 'force_https_redirect', type: 'boolean'),
                new OA\Property(property: 'aliases', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
                new OA\Property(property: 'main', type: 'boolean', example: true, description: 'Make this domain the project\'s main one'),
                new OA\Property(property: 'https_ports', type: 'array', items: new OA\Items(type: 'integer'), example: [443, 8443]),
                new OA\Property(property: 'https_port', type: 'integer', example: 8443),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Domain updated', content: new OA\JsonContent(ref: '#/components/schemas/Domain')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'A deploy is running, so the public URL cannot change now, another request changed the main domain first, or another change to the project\'s domains (a delete, a subdomain create) does not finish in time (`domain_change_running`), or the PHP webserver is being switched (problems[].code webserver_switching; nothing was written, try again once it has ended), or a domain create elsewhere on this engine holds the names lock past the wait while `aliases` change (`error_type` create_in_progress; nothing was written, try again), or a redirect or alias change elsewhere on this engine is still running (`domain_change_running`), or the project is being deleted, or the project\'s own webserver refused the new configuration (`webserver_config_rejected`; the site keeps what it had)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error, an alias already on this engine, a port or main domain refused, or Force HTTPS on a domain with SSL turned off (`ssl_disabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $domain
     * @return DomainResource
     */
    public function update($username, $domain, DomainUpdateRequest $request, DomainAddressChange $address)
    {
        $user = $this->projectOr404($username);

        $domain = $this->domainOr404($user, $domain);

        /**
         * @var array{
         *   document_root?: string,
         *   redirect_enabled?: bool,
         *   redirect_url?: ?string,
         *   force_https_redirect?: bool,
         *   aliases?: ?array<string>,
         *   main?: bool,
         *   https_ports?: list<int>,
         *   https_port?: int
         * }
         */
        $params = $request->validated();
        if (array_key_exists('main', $params)) {
            $params['main'] = $request->boolean('main');
        }

        return DomainSetLock::hold($user, function () use ($user, $domain, $params, $address): DomainResource {
            $domain = $domain->fresh() ?? abort(new JsonResponse(['message' => 'Domain not found'], 404));

            return $this->updateHeld($user, $domain, $params, $address);
        });
    }

    /**
     * The update under the project's {@see DomainSetLock}, with $domain read again once it is held. A redirect or alias
     * change also holds the engine-wide redirects lock: the loop check follows redirects into other projects, so two
     * changes sent together in two projects could both pass it before either was saved. The project's own Apache
     * refusing its configuration answers 409 webserver_config_rejected, its output, which names container paths, logged.
     *
     * @param  array{document_root?: string, redirect_enabled?: bool, redirect_url?: ?string, force_https_redirect?: bool, aliases?: ?array<string>, main?: bool, https_ports?: list<int>, https_port?: int}  $params
     */
    private function updateHeld(User $user, Domain $domain, array $params, DomainAddressChange $address): DomainResource
    {
        ProjectDeleter::assertNotDeleting($user);
        if (($params['force_https_redirect'] ?? false) === true && ! $domain->sslEnabled()) {
            throw ProblemException::one('force_https_redirect', 'ssl_disabled', "{$domain->domain} has SSL turned off: "
                .'it has no HTTPS site to send visitors to, so Force HTTPS would send them to another site.');
        }

        DomainProxying::refuseDocumentRoot($domain, $params);
        $this->refuseHomeInDocumentRoot($user, $params);
        $this->applyRedirect($domain, $params);

        if (array_key_exists('document_root', $params) && $params['document_root'] != $domain->getDocumentRoot()) {
            $this->refuseEngineOwnedDocumentRoot($params['document_root']);
            $this->refuseMissingDocumentRoot($user, $params['document_root']);
            $this->refuseDocumentRootLinkedAway($user, $params['document_root']);
            $domain->setDocumentRoot($params['document_root']);
        }

        if (array_key_exists('force_https_redirect', $params) && $params['force_https_redirect'] != $domain->forceHttpsRedirectEnabled()) {
            $domain->setForceHttpsRedirect($params['force_https_redirect']);
        }

        $previousAliases = $domain->getAliases();
        $write = function () use ($user, $domain, $params, $address, $previousAliases): ?Task {
            $this->replaceAliases($domain, $params);
            if (array_key_exists('aliases', $params) || array_key_exists('redirect_enabled', $params) || array_key_exists('redirect_url', $params)) {
                $this->refuseRedirectLoop($domain, $previousAliases);
            }
            self::refuseWhileWebserverSwitches();
            $redeploy = $address->apply($user, $domain, $params);
            $domain->save();

            return $redeploy;
        };
        $named = array_key_exists('aliases', $params) ? static fn (): ?Task => self::holdNames($write) : $write;
        $redeploy = array_intersect(['aliases', 'redirect_enabled', 'redirect_url'], array_keys($params)) !== []
            ? self::holdRedirects($named) : $named();

        try {
            $domain->projectDomain()->rebuild();
            $reloaded = app(System::class)->reloadWebserver();
        } catch (WebserverConfigRejectedException $e) {
            if ($domain->getAliases() === $previousAliases) {
                throw $e;
            }
            $this->restoreAliases($domain, $previousAliases);

            throw ProblemException::one('aliases', WebserverConfigRejectedException::CODE, 'The webserver refused the '
                .'configuration these aliases make (`nginx -t` failed), so they were not applied and the domain keeps '
                .'its previous aliases. What nginx said is in the engine log.');
        } catch (DockerErrorException $e) {
            self::refuseIfDeleted($user, $e);
            if ($e->isContainerUnavailable()) {
                throw $e;
            }
            report($e);
            if ($domain->getAliases() !== $previousAliases) {
                $this->restoreAliases($domain, $previousAliases);
            }

            throw ProblemException::conflict('domain', WebserverConfigRejectedException::CODE, "The project's webserver "
                .'refused its new configuration, so it was not reloaded and the site keeps the configuration it had. '
                .'What it said is in the engine log.');
        } catch (\Throwable $e) {
            self::refuseIfDeleted($user, $e);
            throw $e;
        }
        PhpErrorLogConfig::followDomains($user);

        return (new DomainResource($domain))->additional([
            'reload_pending' => ! $reloaded,
            'redeploy_task' => $redeploy === null ? null : new TaskResource($redeploy),
        ]);
    }

    #[OA\Delete(
        path: '/projects/{username}/domains/{domain}',
        summary: 'Delete a domain',
        description: 'Removes the domain, its aliases, proxy rules, vhosts and any attached tunnel. '
            .'Its files are kept: the domain directory and its document root stay in the project home, '
            .'listed in `files_kept`, since they may hold the site\'s files or serve another domain. '
            .'Delete them with the file tools when they are no longer needed. '
            .'The domain\'s record and its settings go and are not kept; this cannot be undone. Ask the operator '
            .'to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Domain deleted. `files_kept` lists the home-relative directories left in place', content: new OA\JsonContent(ref: '#/components/schemas/Domain')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: ApiDefinitions::PROTECTED_RESPONSE.' Also answered while a certificate order for the domain runs (`certificate_order_running`) or another delete of it does (`domain_delete_running`), and when a subdomain create or a main-domain switch on the project does not finish in time (`domain_change_running`), and while the PHP webserver is being switched (`webserver_switching`; nothing was removed).', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'The domain is the main domain, or has subdomains', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $domain
     * @return DomainResource
     */
    public function destroy($username, $domain)
    {
        $user = $this->projectOr404($username);

        $domain = $this->domainOr404($user, $domain);

        // Checked under the lock a subdomain create and a main-domain switch take too, so neither can point at this
        // domain while its vhost is being removed.
        $domain = DomainSetLock::hold($user, function () use ($domain): Domain {
            $domain = $domain->fresh() ?? abort(new JsonResponse(['message' => 'Domain not found'], 404));

            if ($refusal = $domain->mainDomainDeleteRefusal()) {
                throw ValidationException::withMessages(['domain' => $refusal]);
            }

            if ($domain->subdomains()->exists()) {
                throw ValidationException::withMessages([
                    'domain' => 'Cannot delete domain with existing subdomains',
                ]);
            }

            CertificateOrderLock::forDelete($domain->domain, function () use ($domain): void {
                self::refuseWhileWebserverSwitches();
                $closesPorts = HttpsPorts::hasExtra($domain);
                $domain->projectDomain()->deleteOnRequest();
                $domain->delete();
                if ($closesPorts) {
                    app(HttpsPortsChange::class)->listenersChanged();
                }
            });

            return $domain;
        });
        self::syncAccount($user, $domain);

        return (new DomainResource($domain))->additional(['files_kept' => $domain->directoriesKeptOnDelete()]);
    }

    #[OA\Post(
        path: '/projects/{username}/domains/{domain}/request-ssl-cert',
        summary: "Request a Let's Encrypt certificate for a domain",
        description: 'Obtains a certificate for the domain from an ACME authority over HTTP-01 and '
            .'installs it, then re-renders the vhost so the site serves it. The challenge is served '
            .'by the running webserver, so nothing goes offline. The name must already resolve to '
            .'this host. Use install-ssl-cert instead when you already hold a certificate.',
        x: ['mcp-description' => "Gets and installs a Let's Encrypt certificate over HTTP-01, without downtime. "
            .'The domain must already resolve to this host.'],
        security: [['bearerAuth' => []]],
        tags: ['Domains'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'staging',
                    type: 'boolean',
                    description: "Rehearse the request against Let's Encrypt's staging authority, which spends no "
                        .'production rate limit. The order runs to the end, but its certificate, which browsers do '
                        .'not trust, is not installed: the domain keeps the certificate it has, and the answer '
                        .'describes the staging certificate with `installed: false` and `rehearsal: true`.',
                    x: ['mcp-description' => 'Rehearse against the untrusted staging authority; nothing is installed, no rate limit spent.']
                ),
                new OA\Property(
                    property: 'dry_run',
                    type: 'boolean',
                    description: 'Report what would be requested and whether the name is eligible '
                        .'(`issuable`, and `ineligible_reason` when it is not), '
                        .'without contacting the authority. This checks only that the name is '
                        .'publicly issuable and the shared-zone rule; it does not resolve DNS, so a '
                        .'name with no A/AAAA record, or one pointing elsewhere, still reports '
                        .'ineligible_reason: null and then fails HTTP-01. Confirm the name resolves '
                        .'to this host before requesting.',
                    x: ['mcp-description' => 'Check eligibility only (issuable name, shared zone); does NOT verify DNS. A name that does not resolve to this host still reports no reason here.']
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Certificate installed, or the plan when dry_run', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another certificate order for the domain is running (`certificate_order_running`), or a delete of it is (`domain_delete_running`); one order per name runs at a time', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 422, description: 'The name cannot be certified, or the authority declined', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function requestSslCert(string $username, string $domain, DomainRequestSslCertRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);

        /** @var ?Domain $model */
        $model = $user->domains()->getQuery()->where('domain', $domain)->first();
        if (! $model) {
            return new JsonResponse(['message' => 'Domain not found'], 404);
        }

        /** @var array{staging?: bool, dry_run?: bool} $params */
        $params = $request->validated();
        $staging = (bool) ($params['staging'] ?? false);

        if (! empty($params['dry_run'])) {
            return new JsonResponse(['data' => ProjectCertificate::plan($model, $staging)]);
        }

        try {
            $status = ProjectCertificate::request($model, $staging);
        } catch (ProblemException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->certificateRefused($model, $e);
        }

        return new JsonResponse(['data' => $status]);
    }

    /**
     * The site keeps the certificate it had, so a failed issue is a refused request (422), not a broken
     * domain. The message is the authority's own where there is one, e.g. "DNS problem: NXDOMAIN ...".
     */
    private function certificateRefused(Domain $model, \Throwable $e): JsonResponse
    {
        return new JsonResponse([
            'message' => "Could not obtain a certificate for {$model->domain}: ".$e->getMessage(),
        ], 422);
    }

    #[OA\Put(
        path: '/projects/{username}/domains/{domain}/install-ssl-cert',
        summary: 'Install a custom SSL certificate on a domain',
        security: [['bearerAuth' => []]],
        tags: ['SSL Certificates'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['cert', 'key'],
            properties: [
                new OA\Property(property: 'cert', type: 'string', description: 'PEM-encoded certificate'),
                new OA\Property(property: 'key', type: 'string', description: 'PEM-encoded private key, or a `vault:<key>` from vault_secret_create (type `key`) holding it'),
                new OA\Property(property: 'ca', type: 'string', description: 'PEM-encoded CA bundle', nullable: true),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'SSL cert installed', content: new OA\JsonContent(ref: '#/components/schemas/Domain')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The PHP webserver is being switched (problems[].code webserver_switching); nothing was written, try again once it has ended', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 422, description: 'The key is encrypted or does not match the certificate, the certificate is expired or not valid yet, it does not cover the domain, it or a CA bundle certificate has a key or signature the webserver refuses to load (RSA under 2048 bits, EC under 224 bits, MD5 or SHA-1), or the CA bundle is not certificates, lacks the issuer of the certificate or makes the chain longer than 16 KB', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $domain
     * @return DomainResource
     */
    public function installSslCert($username, $domain, DomainInstallSslCertRequest $request)
    {
        $user = $this->projectOr404($username);

        $domain = $this->domainOr404($user, $domain);

        /**
         * @var array{
         *   cert: string,
         *   key: string,
         *   ca?: ?string
         * }
         */
        $params = $request->validated();

        $sslOff = ProjectCertificate::sslOffReason($domain);
        if ($sslOff !== null) {
            throw ProblemException::one('domain', 'ssl_disabled', $sslOff);
        }
        // A switch rebuilds every vhost from the files on disk, so an install during it would fail to reload and yet
        // be served once the switch ends.
        ProjectCreator::refuseWhileWebserverSwitches();

        // A domain still being added or removed holds the vhost lock and writes its own certificate files: the
        // install waits for it, so it neither has its files replaced nor writes them under a name that is gone.
        VhostLock::run(function () use ($domain, $user, $params): void {
            if (! VhostLock::stillStored($domain)) {
                abort(new JsonResponse(['message' => 'Domain not found'], 404));
            }
            $hosted = $domain->projectDomain();
            $previous = $hosted->certificateSnapshot();
            $hosted->installCertificate($params['cert'], $params['key'], $params['ca'] ?? '');

            try {
                $user->project()->reloadWebserver();
                app(System::class)->webserver()->reload();
            } catch (WebserverConfigRejectedException $e) {
                // The 409 says the sites keep what they had; with the refused files left in place the next change of
                // any site on the host would be refused too.
                $hosted->restoreCertificateSnapshot($previous);

                throw $e;
            }
        });

        return new DomainResource($domain);
    }

    #[OA\Delete(
        path: '/projects/{username}/domains/{domain}/installed-ssl-cert',
        summary: 'Remove the installed SSL certificate from a domain',
        description: 'Drops the certificate installed on the domain, private key included, and gives the domain the '
            .'certificate a new domain of this engine gets: the engine\'s own where that covers the name, otherwise '
            .'the one the issuer setting names (self-signed by default). Any ACME renewal state for the name is '
            .'forgotten, the webserver is reloaded and the answer is the certificate the domain carries now. '
            .'A domain already on a certificate the engine made keeps it and nothing is issued again. '
            .'A main domain, an addon domain and a subdomain all work; a domain with SSL turned off is refused.',
        x: ['mcp-description' => 'Removes an installed (custom or issued) certificate and puts the domain back on the '
            .'engine\'s own, so nothing of the old one is served or renewed. '
            .'The installed certificate and its private key are gone for good and the engine keeps no copy of '
            .'either. This cannot be undone. Ask the operator to confirm first.'],
        security: [['bearerAuth' => []]],
        tags: ['SSL Certificates'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The certificate the domain carries now', content: new OA\JsonContent(ref: '#/components/schemas/SslCert')),
            new OA\Response(response: 404, description: 'Project or domain not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'The domain has SSL turned off, so it has no certificate to put back', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroyInstalledSslCert(string $username, string $domain): SslCertificateResource
    {
        $user = $this->projectOr404($username);

        return new SslCertificateResource(ProjectCertificate::remove($this->domainOr404($user, $domain)));
    }

    /**
     * The account's PHP handlers, services and default mail sender after a domain was added or removed. A delete of the
     * project that started meanwhile has taken the account away, which answers 409 as a change sent during it does.
     */
    private static function syncAccount(User $user, Domain $domain): void
    {
        try {
            $domain->getUser()->project()->syncPhpHandlersScripts();
            $domain->getUser()->project()->syncServices();
        } catch (\Throwable $e) {
            self::refuseIfDeleted($user, $e);
            throw $e;
        }
        PhpErrorLogConfig::followDomains($user);
    }

    /**
     * @throws ProjectBusyException 409 when the project is being deleted or is gone, which is why $cause failed
     */
    private static function refuseIfDeleted(User $user, \Throwable $cause): void
    {
        try {
            ProjectDeleter::assertNotDeleting($user);
        } catch (ProjectBusyException $busy) {
            Log::info("A domain change of {$user->username} stopped as the project is deleted: ".$cause->getMessage());

            throw $busy;
        }
    }

    /**
     * A switch rebuilds every vhost for the PHP webserver it moves to: a domain written meanwhile had its site routed to
     * that server before it ran, and was down until the switch ended. Asked only once the write passed its own
     * refusals, so a refused write never reads the host.
     *
     * @throws ProblemException 409 webserver_switching
     */
    private static function refuseWhileWebserverSwitches(): void
    {
        ProjectCreator::refuseWhileWebserverSwitches();
    }

    /** The name as DNS writes it, `shop.example.com.`, is the same domain, as one in upper case is. */
    /**
     * A domain of the project or an alias of one, as stored: the relay lets the project send as an alias too, and a
     * receiver looks SPF up on the alias itself, not on the domain it belongs to.
     */
    private function mailDomainOr404(User $user, string $name): string
    {
        $wanted = strtolower(str_ends_with($name, '.') ? substr($name, 0, -1) : $name);
        $domains = $user->domains()->get();
        foreach ($domains as $domain) {
            if (strtolower((string) $domain->domain) === $wanted) {
                return (string) $domain->domain;
            }
        }
        foreach ($domains as $domain) {
            foreach ($domain->getAliases() as $alias) {
                if (strtolower((string) $alias) === $wanted) {
                    return (string) $alias;
                }
            }
        }

        abort(new JsonResponse([
            'message' => 'Domain not found',
        ], 404));
    }

    private function domainOr404(User $user, string $name): Domain
    {
        if (str_ends_with($name, '.')) {
            $name = substr($name, 0, -1);
        }
        /** @var ?Domain */
        $domain = $user->domains()->getQuery()->where('domain', $name)->first();
        if (! $domain) {
            abort(new JsonResponse([
                'message' => 'Domain not found',
            ], 404));
        }

        return $domain;
    }

    /**
     * The names are checked again under the engine-wide names lock: a create of the same name sent alongside this
     * one, to this project or another, has added its row by then.
     *
     * @param  array{domain: string, type: string, no_ssl?: ?bool, aliases: array<mixed>, parent_domain?: ?string}  $params
     *
     * @throws ValidationException
     */
    private function insertUnderNamesLock(User $user, array $params): Domain
    {
        return self::holdNames(function () use ($user, $params): Domain {
            ProjectDeleter::assertNotDeleting($user);
            $this->refuseNameProblem($params['domain'], $params['aliases']);
            $this->refuseZoneProblem($user, $params['domain'], $params['aliases']);
            self::refuseWhileWebserverSwitches();

            /** @var Domain */
            return Domain::create([
                'user_id' => $user->id,
                'domain' => $params['domain'],
                'type' => $params['type'],
                'details' => NewDomain::details($params['domain'], ! empty($params['no_ssl']), $params['aliases'], self::parentOf($params)),
            ]);
        });
    }

    /**
     * Under the engine-wide lock every redirect or alias change checks for a loop and saves under.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private static function holdRedirects(callable $work): mixed
    {
        try {
            return Cache::lock(self::REDIRECTS_LOCK, NewDomain::NAMES_LOCK_SECONDS)
                ->block((int) config('limits.create_lock_wait_seconds', CreateLock::WAIT_SECONDS), $work);
        } catch (LockTimeoutException) {
            throw ProblemException::conflict('domain', DomainSetLock::CODE, 'Another redirect change on this server is still running; try again.');
        }
    }

    /**
     * Under the lock a domain create checks and inserts under, so no other project takes a name checked here.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private static function holdNames(callable $work): mixed
    {
        try {
            return NewDomain::holdNames((int) config('limits.create_lock_wait_seconds', CreateLock::WAIT_SECONDS), $work);
        } catch (LockTimeoutException) {
            abort(new JsonResponse([
                'message' => 'Another domain is being added on this server; try again.',
                'error_type' => 'create_in_progress',
            ], 409));
        }
    }

    /** @throws ValidationException */
    private function refuseWorker(User $user): void
    {
        if (Workload::isWorker($user)) {
            throw ValidationException::withMessages(['domain' => 'A worker has no domain: set the project\'s workload to web first.']);
        }
    }

    private function refuseOverLimit(User $user, string $type): void
    {
        $limit = NewDomain::reachedLimit($user, $type);
        if ($limit !== null) {
            abort(new JsonResponse($type === 'addon'
                ? ['message' => "Addon domains limit of {$limit} reached.", 'error_type' => 'addon_domains_limit_reached']
                : ['message' => "Subdomains limit of {$limit} reached.", 'error_type' => 'subdomains_limit_reached'], 422));
        }
    }

    /**
     * @param  array<string>  $aliases
     *
     * @throws ValidationException
     */
    private function refuseNameProblem(string $name, array $aliases): void
    {
        $problem = NewDomain::nameProblem($name, $aliases);
        if ($problem !== null) {
            throw ValidationException::withMessages(match ($problem[0]) {
                NewDomain::INVALID_DOMAIN => ['domain' => 'Invalid domain name.'],
                NewDomain::WWW_TWICE => ['domain' => "{$problem[1]} still starts with www. once its www. is taken off: send the name without it."],
                NewDomain::DOMAIN_EXISTS => ['domain' => 'Domain already exists.'],
                NewDomain::INVALID_ALIAS => ['aliases' => 'Invalid alias domain name.'],
                NewDomain::SELF_ALIAS => ['aliases' => "{$problem[1]} is the domain itself, not an alias of it."],
                NewDomain::ALIAS_EXISTS => ['aliases' => 'Domain already exists.'],
            });
        }
    }

    /**
     * @param  array<mixed>  $aliases
     *
     * @throws ProblemException
     */
    private function refusePanelAddress(User $user, ?string $name, array $aliases): void
    {
        $problem = NewDomain::panelAddressProblem($user, $name, $aliases);
        if ($problem !== null) {
            throw ProblemException::one($problem['field'], $problem['code'], $problem['message']);
        }
    }

    /**
     * @param  array<mixed>  $aliases
     *
     * @throws ProblemException
     */
    private function refuseClaimProblem(User $user, string $name, array $aliases): void
    {
        $problem = NewDomain::claimProblem((string) $user->username, $name, $aliases);
        if ($problem !== null) {
            throw ProblemException::one($problem['field'], $problem['code'], $problem['message']);
        }
    }

    /**
     * @param  array<mixed>  $aliases
     *
     * @throws ProblemException
     */
    private function refuseProxyZone(?string $name, array $aliases = []): void
    {
        $names = $name === null ? [] : [$name];
        foreach (array_merge($names, $aliases) as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $problem = NewDomain::proxyZoneProblem($candidate);
            if ($problem !== null) {
                throw ProblemException::one('domain', $problem['code'], $problem['message']);
            }
        }
    }

    /**
     * @param  array<mixed>  $aliases
     *
     * @throws ProblemException
     */
    private function refuseZoneProblem(User $user, ?string $name, array $aliases): void
    {
        $problem = NewDomain::zoneProblem($user, $name, $aliases);
        if ($problem !== null) {
            throw ProblemException::one($problem['field'], $problem['code'], $problem['message']);
        }
    }

    /** @param array{type: string, parent_domain?: ?string} $params */
    private static function parentOf(array $params): ?string
    {
        return $params['type'] === 'sub' ? ($params['parent_domain'] ?? null) : null;
    }

    /**
     * The row and the domain on the host, made while no other change to the project's domains runs, so a
     * concurrent delete of the name (or of a subdomain's parent) cannot leave a vhost serving without a row.
     * The domain count is checked again under {@see CreateLock}, where a concurrent create has added its row.
     *
     * @param  array{domain: string, type: string, no_ssl?: ?bool, aliases: array<mixed>, parent_domain?: ?string}  $params
     */
    private function insertAndCreateOnHost(User $user, array $params): Domain
    {
        /** @var Domain $domain */
        $domain = CreateLock::hold($user, 'domains', function () use ($user, $params): Domain {
            $this->refuseOverLimit($user, $params['type']);
            if ($params['type'] === 'sub') {
                $this->assertParentDomain($user, $params);
            }

            return $this->insertUnderNamesLock($user, $params);
        });

        try {
            $this->createOnHostUnlessSwitching($domain, $user, $params);
        } catch (\Exception $e) {
            $domain->delete();
            throw $e;
        }

        return $domain;
    }

    /**
     * Switches start under the vhost lock, so a check made under it holds until the create has reloaded.
     *
     * @param  array{domain: string, type: string, parent_domain?: ?string}  $params
     */
    private function createOnHostUnlessSwitching(Domain $domain, User $user, array $params): void
    {
        VhostLock::run(function () use ($domain, $user, $params): void {
            self::refuseWhileWebserverSwitches();
            $this->createOnHost($domain, $user, $params);
        });
    }

    /**
     * Creates an addon domain, or a subdomain of one of the project's own domains, on the host.
     *
     * @param  array{domain: string, type: string, parent_domain?: ?string}  $params
     *
     * @throws ValidationException
     */
    private function createOnHost(Domain $domain, User $user, array $params): void
    {
        switch ($params['type']) {
            case 'addon':
                $domain->projectDomain()->create();
                break;
            case 'sub':
                $this->assertParentDomain($user, $params);
                $domain->projectDomain()->create();
                break;
            default:
                throw ValidationException::withMessages([
                    'type' => 'Invalid value.',
                ]);
        }
    }

    /**
     * @param  array{domain: string, parent_domain?: ?string}  $params
     *
     * @throws ValidationException
     */
    private function assertParentDomain(User $user, array $params): void
    {
        if (empty($params['parent_domain'])) {
            throw ValidationException::withMessages([
                'parent_domain' => 'Invalid value.',
            ]);
        }
        if (! $user->domains()->getQuery()->where('domain', $params['parent_domain'])->exists()) {
            throw ValidationException::withMessages([
                'parent_domain' => 'Invalid value.',
            ]);
        }
        if (! NewDomain::isBelow($params['domain'], $params['parent_domain'])) {
            throw ValidationException::withMessages([
                'domain' => 'Invalid value.',
            ]);
        }
    }

    /**
     * The document root is relative to the project's home, which the webserver prepends: a root that starts
     * with that home again (as SFTP and the file manager show the path) would point at
     * /home/<user>/home/<user>/... and the site would answer 404.
     *
     * @param  array{document_root?: string}  $params
     *
     * @throws ValidationException
     */
    private function refuseHomeInDocumentRoot(User $user, array $params): void
    {
        $root = $params['document_root'] ?? null;
        $home = "/home/{$user->username}";
        if (! is_string($root) || ($root !== $home && ! str_starts_with($root, $home.'/'))) {
            return;
        }
        $relative = substr($root, strlen($home));
        if (trim($relative, '/') === '') {
            self::refuseTheHomeAsDocumentRoot();
        }
        throw ValidationException::withMessages([
            'document_root' => "The document root is relative to the project's home directory ({$home}): send "
                ."{$relative}, not {$root}.",
        ]);
    }

    /**
     * A root of `/ ` arrives as `/` once the request is trimmed, and would serve the whole home: every domain's folder
     * and the engine's own `.panelalpha` beside them.
     *
     * @throws ValidationException
     */
    private function refuseEngineOwnedDocumentRoot(string $root): void
    {
        $segments = array_values(array_filter(explode('/', $root), static fn (string $part): bool => $part !== '' && $part !== '.'));
        if ($segments === []) {
            self::refuseTheHomeAsDocumentRoot();
        }
        if ($segments[0] === '.panelalpha') {
            throw ValidationException::withMessages([
                'document_root' => 'The .panelalpha folder is the engine\'s own and cannot be a document root.',
            ]);
        }
    }

    /** @throws ValidationException */
    private static function refuseTheHomeAsDocumentRoot(): never
    {
        throw ValidationException::withMessages([
            'document_root' => 'The project home itself cannot be the document root: it holds every domain\'s folder and '
                .'the engine\'s own .panelalpha. Give a folder inside it, such as /example.com/public_html.',
        ]);
    }

    /**
     * The webserver serves the root as given, so one that is not a directory would answer 404. The PHP directives of
     * the domain already refuse it.
     *
     * @throws ValidationException
     */
    private function refuseMissingDocumentRoot(User $user, string $root): void
    {
        if ($user->project()->system()->directoryExists(rtrim($user->project()->homeDirPath(), '/').'/'.ltrim($root, '/'))) {
            return;
        }
        throw ValidationException::withMessages([
            'document_root' => "{$root} is not a directory in the project's home: create it first, then point the domain at it.",
        ]);
    }

    /**
     * The checks above read the root as written; a symlink inside the home could still lead the site out of it, or into
     * the home itself or the engine's own `.panelalpha`, so they are made again on the path the link resolves to.
     *
     * @throws ValidationException
     */
    private function refuseDocumentRootLinkedAway(User $user, string $root): void
    {
        $home = rtrim($user->project()->homeDirPath(), '/');
        $real = $user->project()->system()->filesystem()->existingRealPaths($home, $home.'/'.ltrim($root, '/'));
        if ($real === null) {
            return;
        }
        [$realHome, $realRoot] = $real === false ? ['', ''] : $real;
        if ($real === false || ! str_starts_with($realRoot.'/', $realHome.'/')) {
            throw ValidationException::withMessages([
                'document_root' => "{$root} leads out of the project's home through a symbolic link, so it cannot be a document root.",
            ]);
        }
        $this->refuseEngineOwnedDocumentRoot(substr($realRoot, strlen($realHome)));
    }

    /**
     * Follows the redirect from host to host through this engine's domains and refuses a loop, such as a name
     * added as an alias after the redirect to it was set, or two domains redirecting to each other.
     *
     * @param  list<string>  $previousAliases
     *
     * @throws ValidationException
     */
    private function refuseRedirectLoop(Domain $domain, array $previousAliases): void
    {
        $tunnels = self::tunnelHostnames($domain);
        $own = [...array_map('strtolower', [(string) $domain->domain, ...$domain->getAliases()]), ...$tunnels];
        $through = [];
        $url = $domain->getRedirectUrl();
        while ($url !== null && ($host = RedirectTarget::host($url)) !== null && ! in_array($host, $through, true)) {
            if (in_array($host, $own, true)) {
                throw self::redirectLoop($domain, $host, $through, [...$previousAliases, ...$tunnels]);
            }
            $through[] = $host;
            $next = self::domainServing($host);
            if (! $next instanceof Domain || $next->is($domain)) {
                return;
            }
            $url = $next->getRedirectUrl();
        }
    }

    /**
     * @param  list<string>  $through
     * @param  list<string>  $previousAliases
     */
    private static function redirectLoop(Domain $domain, string $host, array $through, array $previousAliases): ValidationException
    {
        if ($through === [] && in_array($host, self::tunnelHostnames($domain), true)) {
            return self::redirectToOwnTunnel($domain, $host);
        }
        $added = ! in_array($host, array_map('strtolower', [(string) $domain->domain, ...$previousAliases]), true);
        if ($through === [] && $added) {
            return ValidationException::withMessages([
                'aliases' => "{$domain->domain} redirects to {$host}: as its alias, every request would be redirected to itself again. "
                    .'Change or turn off the redirect first.',
            ]);
        }
        if ($through === []) {
            return ValidationException::withMessages([
                'redirect_url' => "The domain cannot redirect to itself ({$domain->domain} or one of its aliases): every request would be redirected again.",
            ]);
        }

        return ValidationException::withMessages([
            $added ? 'aliases' : 'redirect_url' => "{$domain->domain} redirects to ".implode(', which redirects to ', $through)
                .", which redirects back to {$host}: every request would be redirected in a circle.",
        ]);
    }

    /**
     * @param  array{redirect_enabled?: bool, redirect_url?: ?string}  $params
     *
     * @throws ValidationException when enabling a redirect with no URL sent or stored
     */
    private function applyRedirect(Domain $domain, array $params): void
    {
        if (! array_key_exists('redirect_enabled', $params) && array_key_exists('redirect_url', $params)) {
            $this->applyRedirectUrlAlone($domain, $params['redirect_url']);

            return;
        }

        if (array_key_exists('redirect_enabled', $params) && ! $params['redirect_enabled'] && $domain->redirectEnabled()) {
            $domain->disableRedirect();
        }

        if (array_key_exists('redirect_enabled', $params) && $params['redirect_enabled']) {
            $redirectUrl = $params['redirect_url'] ?? $domain->getRedirectUrl();
            if (empty($redirectUrl)) {
                throw ValidationException::withMessages([
                    'redirect_url' => 'Enter the URL to redirect the domain to.',
                ]);
            }
            $redirectUrl = RedirectTarget::ascii($redirectUrl);
            $this->assertNotRedirectingToItself($domain, $redirectUrl);
            if ($redirectUrl != $domain->getRedirectUrl()) {
                $domain->setRedirectUrl($redirectUrl);
            }
        }
    }

    /**
     * `redirect_url` sent without `redirect_enabled` changes the target of a redirect that is on. On a domain
     * that does not redirect it is refused rather than turning the redirect on, which would send the site's
     * visitors away.
     *
     * @throws ValidationException
     */
    private function applyRedirectUrlAlone(Domain $domain, ?string $redirectUrl): void
    {
        $redirectUrl = $redirectUrl === null ? '' : trim($redirectUrl);
        if (! $domain->redirectEnabled()) {
            if ($redirectUrl === '') {
                return;
            }
            throw ValidationException::withMessages([
                'redirect_url' => "{$domain->domain} does not redirect: send `redirect_enabled: true` with the URL to turn the redirect on.",
            ]);
        }
        if ($redirectUrl === '') {
            throw ValidationException::withMessages([
                'redirect_url' => 'Enter the URL to redirect the domain to, or send `redirect_enabled: false` to turn the redirect off.',
            ]);
        }

        $redirectUrl = RedirectTarget::ascii($redirectUrl);
        $this->assertNotRedirectingToItself($domain, $redirectUrl);
        if ($redirectUrl != $domain->getRedirectUrl()) {
            $domain->setRedirectUrl($redirectUrl);
        }
    }

    /**
     * Every request to the domain is redirected, so a target on the domain itself (or one of its aliases, served by the
     * same vhost) redirects forever.
     *
     * @throws ValidationException
     */
    private function assertNotRedirectingToItself(Domain $domain, string $redirectUrl): void
    {
        $names = array_map('strtolower', [$domain->domain, ...$domain->getAliases()]);
        $host = RedirectTarget::host($redirectUrl);
        if (in_array($host, $names, true)) {
            throw ValidationException::withMessages([
                'redirect_url' => "The domain cannot redirect to itself ({$domain->domain} or one of its aliases): every request would be redirected again.",
            ]);
        }
        if ($host !== null && in_array($host, self::tunnelHostnames($domain), true)) {
            throw self::redirectToOwnTunnel($domain, $host);
        }
    }

    /** A tunnel hostname reaches the vhost of the domain it is attached to, and so its redirect. */
    private static function domainServing(string $host): ?Domain
    {
        $domain = Domain::findByNameOrAlias($host) ?? Tunnel::findByHostname($host)?->domain;

        return $domain instanceof Domain ? $domain : null;
    }

    /**
     * A tunnel attached to the domain reaches the same vhost, so its redirect answers there too.
     *
     * @return list<string>
     */
    private static function tunnelHostnames(Domain $domain): array
    {
        /** @var list<string> */
        return array_values(array_map('strtolower', $domain->tunnels()->getQuery()->pluck('hostname')->all()));
    }

    private static function redirectToOwnTunnel(Domain $domain, string $host): ValidationException
    {
        return ValidationException::withMessages([
            'redirect_url' => "{$host} is a tunnel hostname of {$domain->domain} and reaches the same site, so every request would be redirected again.",
        ]);
    }

    /**
     * A present `aliases` key is the new list, so `[]` removes them all; an absent key leaves them alone.
     *
     * @param  array{aliases?: ?array<mixed>}  $params
     *
     * @throws ValidationException
     */
    private function replaceAliases(Domain $domain, array $params): void
    {
        if (array_key_exists('aliases', $params)) {
            $domain->removeAliases();
            foreach ($params['aliases'] ?? [] as $alias) {
                $this->assertAliasAvailable($domain, $alias);
                try {
                    $domain->addAlias($alias);
                } catch (AliasUnavailableException) {
                    throw ValidationException::withMessages(['aliases' => "Domain alias {$alias} is not available"]);
                }
            }
        }
    }

    /**
     * Puts back the aliases a refused change replaced, and the vhost they render. The reload was never sent, so the
     * running webserver still has them; a render that fails is only logged, as the refusal is what the caller hears.
     *
     * @param  list<string>  $aliases
     */
    private function restoreAliases(Domain $domain, array $aliases): void
    {
        $domain->setDetails(['aliases' => $aliases]);
        $domain->save();
        try {
            $domain->projectDomain()->rebuild();
        } catch (\Throwable $e) {
            Log::warning("Restoring the aliases of {$domain->domain} after a refused reload failed: ".$e->getMessage());
        }
    }

    /**
     * Checks what addAlias() would refuse, tunnel hostnames included, so it is a 422 rather than a bare 500.
     *
     * @throws ValidationException
     */
    private function assertAliasAvailable(Domain $domain, mixed $alias): void
    {
        if (! is_string($alias) || ! DomainName::isAliasName($alias)) {
            throw ValidationException::withMessages([
                'aliases' => 'Invalid alias domain name.',
            ]);
        }
        // The availability check skips the domain's own row, so its own name is refused here as an alias of itself.
        if (strcasecmp($alias, (string) $domain->domain) === 0) {
            throw ValidationException::withMessages([
                'aliases' => "{$alias} is the domain itself, not an alias of it.",
            ]);
        }
        $this->refusePanelAddress($domain->getUser(), null, [$alias]);
        if (! $domain->isAliasAvailable($alias) || NewDomain::isProjectName($alias, (int) $domain->user_id)) {
            throw ValidationException::withMessages([
                'aliases' => "Domain alias {$alias} is not available",
            ]);
        }
        $this->refuseClaimProblem($domain->getUser(), $domain->domain, [$alias]);
        $this->refuseProxyZone(null, [$alias]);
        $this->refuseZoneProblem($domain->getUser(), null, [$alias]);
    }
}
