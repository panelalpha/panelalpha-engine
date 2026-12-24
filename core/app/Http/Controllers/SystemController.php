<?php

namespace App\Http\Controllers;

use App\Auth\SystemProjects;
use App\Auth\TokenAbilities;
use App\Exceptions\DockerErrorException;
use App\Exceptions\ProblemException;
use App\Http\Requests\EximConfigUpdateRequest;
use App\Http\Requests\EximTestEmailSendRequest;
use App\Http\Requests\System\Ipv4NatMapUpsertRequest;
use App\Http\Requests\SystemUpdateCheckRequest;
use App\Http\Responses\Refusal;
use App\Lib\Deploy\Platform\RecipeSource\RecipeUpdater;
use App\Lib\Deploy\Telemetry\HostFacts;
use App\Lib\Domains\DomainAllocator;
use App\Lib\Domains\DomainPlan;
use App\Lib\Domains\NamingBaseSetting;
use App\Lib\Host\ApiFeatures;
use App\Lib\Mail\EximConfigSecrets;
use App\Lib\Project\ProjectCreator;
use App\Lib\Ssl\CertificateFacts;
use App\Lib\Ssl\CertificateStatus;
use App\Lib\Ssl\EngineCertificate;
use App\Lib\Ssl\EngineCertificateRequest;
use App\Lib\Ssl\Issuers;
use App\Lib\Ssl\SharedZones;
use App\Models\BackupContainer;
use App\Models\Ipv4NatMap;
use App\Models\Setting;
use App\Models\User;
use App\Rules\AcmeDirectoryUrl;
use App\Support\ServerTiming;
use App\System;
use App\System\AccountContainers;
use App\System\HostScriptReport;
use App\System\Network;
use App\System\PanelEditionSwitch;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\PhpServer;
use App\System\Services\Webserver\ProxyServer;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SystemController extends Controller
{
    /** The slow, host-wide parts of GET /system/info (each a broker call) are kept this long. */
    public const INFO_CACHE_SECONDS = 60;

    public const INFO_CACHE_PREFIX = 'system-info:';

    /** The served certificate's facts, keyed by its contents: a new certificate is a new key. */
    public const CERTIFICATE_FACTS_CACHE_SECONDS = 3600;

    /** The code of a webserver config entry the running webserver has no such setting for. */
    public const WEBSERVER_CONFIG_UNSUPPORTED = 'webserver_config_unsupported';

    #[OA\Get(
        path: '/system/info',
        summary: 'Get system information',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'System info', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/SystemInfo')],
            )),
        ],
    )]
    public function info(): JsonResponse
    {
        $system = new System;
        $webserver = $system->webserver();
        $url = self::engineUrl();
        $caller = TokenAbilities::forCurrentRequest();
        $timing = new ServerTiming;

        $data = [
            'version' => config('system.version'),
            'features' => ApiFeatures::ALL,
            'url' => $url !== '' ? $url : null,
            'api_url' => $url !== '' ? $url.'/api' : null,
            'mcp_url' => $url !== '' ? $url.'/mcp' : null,
            'cert_domain' => Setting::get('cert_domain'),
            'default_tunnel' => self::defaultTunnel(),
            'served_certificate' => $timing->measure('certificate', fn () => self::servedCertificate($url)),
            ...$timing->measure('domains', fn () => self::sitesDomain()),
            'default_ipv4' => Setting::get('default_ipv4'),
            'host' => $timing->measure('host', fn () => self::host($caller, $system)),
            'default_ipv6' => Setting::get('default_ipv6'),
            'default_backup_container' => self::defaultBackupContainer(),
            'ipv4_nat_mode' => Ipv4NatMap::isNatModeEnabled(),
            'ipv4_nat_maps' => Ipv4NatMap::all(),
            'webserver' => $timing->measure('webserver', fn () => $webserver->getDetails()),
            'latest_webserver_change' => $timing->measure('webserver_change', fn () => $system->getLatestChangeWebserverInfo()),
            'latest_update' => $timing->measure('update', fn () => $system->getLatestUpdateInfo()),
            'panelalpha_online' => self::panelalphaOnline(),
            'unreadable_secrets' => $timing->measure('secrets', fn () => self::unreadableSecrets($caller, SystemProjects::forRequest()->unlist(User::query())->cursor())),
            'orphan_account_containers' => $timing->measure('orphans', fn () => self::orphanAccountContainers($system, $caller)),
            'tenant_network_firewall' => $timing->measure('tenant_firewall', fn () => (new HostScriptReport($system, HostScriptReport::TENANT_NETWORK_FIREWALL))->reportFor($caller)),
            'host_firewall' => $timing->measure('host_firewall', fn () => (new HostScriptReport($system, HostScriptReport::HOST_FIREWALL))->reportFor($caller)),
            'quota_module' => $timing->measure('quota_module', fn () => (new HostScriptReport($system, HostScriptReport::QUOTA_MODULE))->reportFor($caller)),
            'recipes' => $timing->measure('recipes', fn () => self::recipes()),
        ];

        // What each part took, for a client (or a test) to see which one is slow without a profiler.
        return new JsonResponse([
            'data' => self::withoutHostDetails($caller, $data),
        ], 200, ['Server-Timing' => $timing->header()]);
    }

    /**
     * A token scoped to projects is told what its projects run on, not how the host is run, as it gets no `host`: the
     * update and webserver-change runs (their pids, log directories and output), where the default backup store sits
     * on disk, and the webserver's metadata (the LiteSpeed web panel's port and user, and LiteSpeed's serial number)
     * are left out.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function withoutHostDetails(TokenAbilities $caller, array $data): array
    {
        if (! $caller->isProjectScoped()) {
            return $data;
        }
        $data['latest_update'] = null;
        $data['latest_webserver_change'] = null;
        if (is_array($data['default_backup_container'] ?? null)) {
            unset($data['default_backup_container']['location']);
        }
        if (is_array($data['webserver'] ?? null)) {
            $data['webserver']['metadata'] = [];
        }

        return $data;
    }

    /**
     * Where the app recipes come from and what the last download found; null when the store cannot be read.
     *
     * @return ?array<string, mixed>
     */
    public static function recipes(): ?array
    {
        try {
            return RecipeUpdater::fromConfig()->status();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The configured default_tunnel, raw; null while unset. Only `none` changes the ladder. */
    public static function defaultTunnel(): ?string
    {
        return Setting::get(DomainPlan::SETTING_DEFAULT_TUNNEL);
    }

    /**
     * The store the host backs up into when a caller names none; null while the
     * host has none. Credentials are never part of it.
     *
     * @return ?array{id: int, name: string, driver: string, location: string}
     */
    public static function defaultBackupContainer(): ?array
    {
        $container = BackupContainer::defaultContainer();
        if ($container === null) {
            return null;
        }

        return [
            'id' => $container->id,
            'name' => $container->name,
            'driver' => $container->driver,
            'location' => $container->location,
        ];
    }

    /** The URL a client should use: APP_URL, which the certificate scripts keep on the name the served certificate was issued for. */
    private static function engineUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /**
     * Where a project created without a domain of its own lands (<name>.<sites_base_domain>), and whether
     * sites there can hold a real certificate: a caller cannot know either without it.
     *
     * @return array{sites_base_domain: mixed, project_domain_bases: list<array<string, mixed>>, sites_certificates: array{issuer: string, shared_zone: bool, shared_zone_issuance: bool, auto_issuance: bool}}
     */
    private static function sitesDomain(): array
    {
        $base = Setting::get('default_wildcard_domain');

        return [
            'sites_base_domain' => $base,
            'project_domain_bases' => DomainAllocator::projectDomainBases(),
            'sites_certificates' => [
                'issuer' => Issuers::configured()->id(),
                'shared_zone' => $base === null || SharedZones::covers((string) $base),
                'shared_zone_issuance' => Issuers::sharedZoneIssuanceAllowed(),
                'auto_issuance' => Issuers::automaticIssuanceEnabled(),
            ],
        ];
    }

    /**
     * Why new projects stopped getting panelalpha.online names, e.g. a used-up site quota; null once a label is sold again.
     *
     * @return array{last_error: ?array<string, mixed>}
     */
    private static function panelalphaOnline(): array
    {
        return [
            'last_error' => DomainAllocator::lastOnlineError(),
        ];
    }

    /**
     * Account containers no project owns; a token scoped to projects sees only
     * those of the projects in its scope. Reported only: the operator removes
     * them, the engine never does.
     *
     * @return array{count: ?int, containers: list<array<string, string>>, warning: ?string}
     */
    private static function orphanAccountContainers(System $system, TokenAbilities $caller): array
    {
        $within = $caller->projects();

        return Cache::remember(
            self::INFO_CACHE_PREFIX.'orphans:'.sha1((string) json_encode($within)),
            self::INFO_CACHE_SECONDS,
            static fn (): array => (new AccountContainers($system))->orphanReport(User::query()->pluck('username'), $within),
        );
    }

    /**
     * The machine's facts: `docker info` through the broker is most of what they cost, and they do not change between
     * two looks a few seconds apart, as a panel page's parallel requests are.
     *
     * @return ?array<string, mixed>
     */
    private static function host(TokenAbilities $caller, System $system): ?array
    {
        if ($caller->isProjectScoped()) {
            return null;
        }

        return Cache::remember(self::INFO_CACHE_PREFIX.'host', self::INFO_CACHE_SECONDS, static fn (): array => HostFacts::host($system));
    }

    /**
     * The one place that names the APP_KEY: a project only knows it cannot
     * decode its secrets, the server knows that many projects at once point
     * at the key. A token scoped to projects sees only the projects in its scope.
     *
     * @param  iterable<User>  $users
     * @return array{count: int, projects: list<string>, warning: ?string}
     */
    public static function unreadableSecrets(TokenAbilities $caller, iterable $users): array
    {
        $projects = [];
        foreach ($users as $user) {
            if ($caller->mayReachProject((string) $user->username) && $user->unreadableSecrets() !== []) {
                $projects[] = (string) $user->username;
            }
        }

        $warning = $projects === [] ? null : count($projects).' project(s) hold secrets the engine cannot '
            .'decode: '.implode(', ', $projects).'. The APP_KEY may be invalid, or changed since they were '
            .'stored. Restore the previous APP_KEY before those projects are saved again, or their secrets are '
            .'stored empty.';

        return ['count' => count($projects), 'projects' => $projects, 'warning' => $warning];
    }

    /**
     * The certificate `:2011` presents, and whether it is right for the URL clients are told to use. Reads the
     * file, not `cert_domain` (the last name the scripts issued for): an unnamed engine, or one whose domain
     * request failed, serves the address certificate. The status is judged against the host clients connect to.
     *
     * @return array<string, mixed>|null null when there is no readable
     *                                   certificate on disk at all
     */
    private static function servedCertificate(string $url): ?array
    {
        $pem = (new EngineCertificate)->served();
        if ($pem === null) {
            return null;
        }

        // Parsing and checking the chain against the trust store is the cost: the same certificate gives the same facts.
        $facts = Cache::remember(
            self::INFO_CACHE_PREFIX.'certificate:'.sha1($pem),
            self::CERTIFICATE_FACTS_CACHE_SECONDS,
            static fn (): ?array => CertificateFacts::fromPem($pem),
        );
        if (! is_array($facts)) {
            return null;
        }

        $connectedHost = (string) (parse_url($url, PHP_URL_HOST) ?: '');

        return ['names' => $facts['domains']]
            + CertificateStatus::of($facts, $connectedHost);
    }

    #[OA\Get(
        path: '/system/ssl-config',
        summary: 'How certificates for project sites are obtained',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'SSL configuration', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
        ],
    )]
    public function getSslConfig(): JsonResponse
    {
        return new JsonResponse(['data' => self::sslConfig()]);
    }

    #[OA\Put(
        path: '/system/ssl-config',
        summary: 'Set how certificates for project sites are obtained',
        description: 'Only the fields present are changed. `issuer` self_signed (the default) means '
            ."the engine signs each project domain's certificate itself as the domain is created; acme means it "
            .'obtains one from an authority over HTTP-01 right then, which needs the domain to resolve to this '
            .'host. Either way `auto_issuance` replaces a self-signed one later, once the DNS points here. `sites_base_domain` is what a project without a domain of its '
            .'own is named under: <project>.<that>.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'issuer', type: 'string', enum: ['self_signed', 'acme'], nullable: true),
                new OA\Property(
                    property: 'sites_base_domain', maxLength: 253,
                    type: 'string',
                    nullable: true,
                    description: 'The domain new projects are named under. Empty clears it. A wildcard '
                        .'zone the fleet shares is accepted and reported as shared_zone: certificates '
                        .'there spend an allowance every engine on it draws on.'
                ),
                new OA\Property(
                    property: 'acme_directory_url', maxLength: 2048,
                    type: 'string',
                    nullable: true,
                    description: "Any RFC 8555 directory URL. 'staging' and 'live' are shorthands for "
                        ."Let's Encrypt's. Empty restores the default."
                ),
                new OA\Property(property: 'acme_email', maxLength: 255, type: 'string', nullable: true, description: 'ACME account contact; empty clears it.'),
                new OA\Property(
                    property: 'shared_zone_issuance',
                    type: 'boolean',
                    nullable: true,
                    description: 'Whether to obtain certificates for names on a wildcard zone the whole '
                        .'fleet shares (panelalpha.direct, nip.io, sslip.io). Off by default: those are '
                        ."one registered domain each for every engine, and Let's Encrypt counts 50 new "
                        .'certificates per registered domain per week across all of them. On, a project '
                        .'on the default name gets a real certificate like any other; off, it keeps the '
                        .'self-signed one and the reason is logged. Domains a customer owns are never '
                        .'affected either way.'
                ),
                new OA\Property(
                    property: 'auto_issuance',
                    type: 'boolean',
                    nullable: true,
                    description: "Whether a project domain still on the engine's self-signed certificate is "
                        ."given a Let's Encrypt one once its DNS points here, checked every five minutes "
                        .'with a growing wait per name. On by default; the shared-zone rule above still applies.'
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Updated configuration', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function updateSslConfig(Request $request): JsonResponse
    {
        /** @var array{issuer?: ?string, sites_base_domain?: ?string, acme_directory_url?: ?string, acme_email?: ?string, shared_zone_issuance?: ?bool, auto_issuance?: ?bool} $params */
        $params = $request->validate([
            'issuer' => 'string|nullable|in:self_signed,acme',
            'sites_base_domain' => 'string|nullable|max:253',
            'acme_directory_url' => ['nullable', 'string', 'max:2048', new AcmeDirectoryUrl],
            'acme_email' => 'email|nullable|max:255',
            'shared_zone_issuance' => 'boolean|nullable',
            'auto_issuance' => 'boolean|nullable',
        ]);

        if (array_key_exists('sites_base_domain', $params)) {
            self::saveSitesBaseDomain((string) $params['sites_base_domain']);
        }

        foreach (['issuer' => 'ssl_issuer', 'acme_directory_url' => 'acme_directory_url', 'acme_email' => 'acme_email'] as $field => $setting) {
            if (array_key_exists($field, $params)) {
                self::setOrForget($setting, trim((string) $params[$field]));
            }
        }

        if (array_key_exists('shared_zone_issuance', $params)) {
            Setting::set('ssl_shared_zone_issuance', $params['shared_zone_issuance'] ? '1' : '0');
        }

        if (array_key_exists('auto_issuance', $params)) {
            Setting::set('ssl_auto_issuance', $params['auto_issuance'] === false ? '0' : '1');
        }

        return new JsonResponse(['data' => self::sslConfig()]);
    }

    /**
     * Only an empty value clears the setting: one made of dots alone trims to nothing, and is refused.
     *
     * @throws ValidationException when the name cannot carry publicly issued certificates
     */
    private static function saveSitesBaseDomain(string $requested): void
    {
        $base = strtolower(trim($requested, " \t\n\r\0\x0B."));
        $cleared = trim($requested) === '';
        if (! $cleared && ($base === '' || ! SharedZones::isPubliclyIssuable($base))) {
            throw ValidationException::withMessages([
                'sites_base_domain' => ($base === '' ? trim($requested) : $base).' is not a hostname sites can be named under.',
            ]);
        }
        NamingBaseSetting::save('default_wildcard_domain', $base);
    }

    /** An emptied value removes the setting, so it reads back as null rather than "". */
    private static function setOrForget(string $setting, string $value): void
    {
        if ($value === '') {
            Setting::forget($setting);

            return;
        }
        Setting::set($setting, $value);
    }

    /**
     * `shared_zone` is true while the sites sit on a zone every engine issues under: a cost for the
     * operator to weigh, not a refusal. `shared_zone_issuance` says whether this engine will issue
     * there; it is off by default, since spending an allowance the whole fleet draws on is a decision.
     *
     * @return array<string, mixed>
     */
    private static function sslConfig(): array
    {
        $base = Setting::get('default_wildcard_domain');

        return [
            'issuer' => Issuers::configured()->id(),
            'sites_base_domain' => $base !== null && $base !== '' ? $base : null,
            'shared_zone' => $base === null || $base === '' || SharedZones::covers((string) $base),
            'shared_zone_issuance' => Issuers::sharedZoneIssuanceAllowed(),
            'auto_issuance' => Issuers::automaticIssuanceEnabled(),
            'acme_directory_url' => Issuers::directoryUrl(),
            'acme_email' => Issuers::email(),
        ];
    }

    #[OA\Put(
        path: '/system/engine-certificate',
        summary: "Request the engine's own Let's Encrypt certificate",
        description: 'Obtains the certificate :2011 serves, for `domain` or the cert_domain setting. '
            ."**This briefly takes every hosted site offline**: certbot needs the host's :80 and "
            .'sites-http holds it, so the webserver is stopped for the length of the challenge and '
            .'brought back after — usually seconds. It is not the mechanism project certificates '
            .'use. Blocks until the request finishes, up to 15 minutes. Use dry_run first: it runs '
            .'the full challenge against staging and writes nothing.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'domain', maxLength: 253, type: 'string', nullable: true, description: 'The name to certify; default: the cert_domain setting. Required when that setting is empty.'),
                new OA\Property(property: 'email', maxLength: 255, type: 'string', nullable: true, description: 'ACME account email; default: the cert_email setting.'),
                new OA\Property(property: 'ip', type: 'string', nullable: true, description: 'The public address, when detection gets it wrong.'),
                new OA\Property(property: 'staging', type: 'boolean', nullable: true, description: "Let's Encrypt staging: untrusted, spends no rate limit."),
                new OA\Property(property: 'force_renewal', type: 'boolean', nullable: true),
                new OA\Property(property: 'skip_dns_check', type: 'boolean', nullable: true, description: 'Do not verify the name resolves to this host first.'),
                new OA\Property(property: 'dry_run', type: 'boolean', nullable: true, description: 'Full challenge, no certificate, nothing installed.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Requested; the served certificate is reported back', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 422, description: 'The certificate was not issued, or no domain was named and there is no cert_domain setting; the served one is unchanged', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function requestEngineCertificate(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $params */
        $params = $request->validate([
            'domain' => 'string|nullable|max:253',
            'email' => 'email|nullable|max:255',
            'ip' => 'ip|nullable',
            'staging' => 'boolean|nullable',
            'force_renewal' => 'boolean|nullable',
            'skip_dns_check' => 'boolean|nullable',
            'dry_run' => 'boolean|nullable',
        ]);

        self::assertCertificateNameChosen($params);

        $result = EngineCertificateRequest::run(
            new System,
            [
                'domain' => isset($params['domain']) ? (string) $params['domain'] : null,
                'email' => isset($params['email']) ? (string) $params['email'] : null,
                'ip' => isset($params['ip']) ? (string) $params['ip'] : null,
            ],
            self::certificateFlags($params)
        );

        $url = self::engineUrl();

        if (! $result['successful']) {
            throw ValidationException::withMessages([
                'domain' => 'The certificate was not issued; the served certificate is unchanged. '
                    .$result['output'],
            ]);
        }

        return new JsonResponse([
            'data' => [
                'cert_domain' => $result['cert_domain'],
                'url' => $url !== '' ? $url : null,
                'served_certificate' => self::servedCertificate($url),
                'output' => $result['output'],
            ],
        ]);
    }

    /**
     * With neither `domain` nor a cert_domain setting the script would derive a name from the public address and
     * serve a certificate for that name alone on :2011, stopping every site for the challenge, and a client that
     * reaches the engine by its address could no longer verify it. The API asks for the name instead; the console
     * command keeps the derived default.
     *
     * @param  array<string, mixed>  $params
     */
    private static function assertCertificateNameChosen(array $params): void
    {
        if (trim((string) ($params['domain'] ?? '')) !== '' || trim((string) Setting::get('cert_domain')) !== '') {
            return;
        }

        throw ValidationException::withMessages([
            'domain' => 'Name the domain to certify: this engine has no cert_domain setting to renew. '
                .'Nothing was requested and the served certificate is unchanged.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string> the certificate script's flags the request switched on
     */
    private static function certificateFlags(array $params): array
    {
        $flags = [];
        foreach (['staging' => 'staging', 'force_renewal' => 'force-renewal', 'skip_dns_check' => 'skip-dns-check', 'dry_run' => 'dry-run'] as $field => $flag) {
            if (! empty($params[$field])) {
                $flags[] = $flag;
            }
        }

        return $flags;
    }

    #[OA\Get(
        path: '/system/update',
        summary: 'Check whether a newer engine release is available',
        description: 'Compares the running release with the newest engine release the PanelAlpha Hub publishes, and '
            .'changes nothing. The Hub\'s answer is kept for up to an hour; `refresh=1` asks again. A Hub that cannot '
            .'be reached or names no engine release is `status: unknown` with the reason.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        x: ['mcp-description' => 'Says whether a newer engine release is available: the running and the newest version, when the newest was published and its release notes, and what system_update would do (status update_available, up_to_date, older_available or unknown). Changes nothing. Cached up to an hour; refresh=1 checks again.'],
        parameters: [
            new OA\Parameter(name: 'refresh', in: 'query', required: false, description: '1 asks the PanelAlpha Hub again instead of returning the kept answer', schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The comparison', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EngineUpdateCheck')],
            )),
            new OA\Response(response: 422, description: '`refresh` is not a boolean', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function updateCheck(SystemUpdateCheckRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => app(System::class)->updateCheck()->check($request->refresh())]);
    }

    #[OA\Put(
        path: '/system/update',
        summary: 'Update the engine to its newest release',
        description: 'Replaces the engine\'s code with the newest release and restarts the engine stack: while the code '
            .'is replaced and the new release starts, API and MCP requests answer 503 `engine_updating` (with '
            .'`Retry-After`) or disconnect, for a few minutes, while hosted sites keep running. It runs in the background and '
            .'answers at once; read how it ended from `latest_update` in GET /system/info. A release older than the '
            .'running one is refused (`result: refused`); a newer commit of the running version is installed as an '
            .'update within the release, and when the newest release is the running commit nothing changes '
            .'(`result: up_to_date`). A run that fails after replacing the engine\'s files puts the previous '
            .'release back (`result: rolled_back`); database migrations the new release ran stay.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [new OA\Property(property: 'license_key', type: 'string', nullable: true, description: 'Accepted for older callers; ignored')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'The update has started; `data` is its run, still pending', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/EngineUpdateRun')],
            )),
            new OA\Response(response: 409, description: 'An update, or a switch of the panel\'s edition (`panel_edition_switch_running`), is already running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function update(Request $request): JsonResponse
    {
        /**
         * @var array{
         *   license_key?: ?string,
         * }
         */
        $params = $request->validate([
            'license_key' => 'nullable|string',
        ]);
        $licenseKey = null;
        if (! empty($params['license_key'])) {
            $licenseKey = $params['license_key'];
        }

        $system = app(System::class);

        if ($system->isUpdateScriptRunning()) {
            return new JsonResponse([
                'message' => 'Update script is already running',
            ], 409);
        }
        // The switch runs the installer, which an update replaces under it.
        if (app(PanelEditionSwitch::class)->isRunning()) {
            return Refusal::json(409, 'update', SystemPanelEditionController::SWITCHING, 'A switch of the panel\'s edition is '
                .'running; update the engine once it has finished.', null);
        }

        $system->runUpdateScript($licenseKey);

        $currentUpdate = $system->getLatestUpdateInfo();

        return new JsonResponse([
            'data' => $currentUpdate,
        ]);
    }

    #[OA\Get(
        path: '/system/webserver',
        summary: 'Read the request flow: proxy server, PHP webserver and PHP',
        description: 'A request goes proxy server -> PHP webserver -> PHP. The proxy server (nginx-proxy, on 80/443) does '
            .'TLS, ModSecurity, site passwords, logs and statistics, and routes Docker projects and the panel directly. '
            .'The PHP webserver serves PHP hosting sites behind it: Apache in each account container (`account`, the '
            .'default) or one shared apache, nginx, litespeed or openlitespeed. PHP runs in the account container: '
            .'php-fpm, or lsphp behind the LiteSpeed family.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'The request flow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/WebserverDetails')],
            )),
        ],
    )]
    public function webserverDetails(): JsonResponse
    {
        return new JsonResponse(['data' => app(System::class)->webserver()->getDetails()]);
    }

    #[OA\Put(
        path: '/system/proxy-server',
        summary: 'Choose the proxy server: nginx-proxy, or the customer\'s webserver at the edge',
        description: 'Chooses what holds 80/443. `nginx-proxy` (the default) does everything there: TLS, Docker projects, '
            .'the panel, ModSecurity and site passwords, and PHP sites through the PHP webserver behind it. Any other '
            .'value is an edge server: apache, nginx, litespeed or openlitespeed holds 80/443 exactly as before Docker '
            .'projects existed, serves the PHP sites itself, and forwards one generic vhost per Docker project and one '
            .'for the bare host IP to nginx-proxy on 127.0.0.1:8099, which keeps routing Docker projects and binding '
            .'the panel\'s Admin Area on :8443, projects\' extra HTTP ports and raw TCP/UDP. Choosing an edge server '
            .'sets the PHP webserver to it; choosing `nginx-proxy` makes the edge server the shared PHP webserver '
            .'behind nginx-proxy. The switch rebuilds every project and runs in the background; read how it ended from '
            .'`latest_webserver_change` in GET /system/info.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['proxy_server'],
            properties: [
                new OA\Property(
                    property: 'proxy_server',
                    type: 'string',
                    enum: ProxyServer::CHOICES,
                    description: 'nginx-proxy (the default), or apache, nginx, litespeed or openlitespeed at the edge.',
                ),
                new OA\Property(property: 'serial_number', type: 'string', nullable: true, description: 'LiteSpeed only: its serial number; without one LiteSpeed starts on its trial.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'The switch has started; or, when that proxy server already runs, nothing is run and `data` is the latest change run', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string', description: 'Only when that proxy server is already active'),
                    new OA\Property(property: 'data', type: 'object', nullable: true),
                ],
            )),
            new OA\Response(response: 422, description: 'An unknown proxy server, or a serial number for anything but LiteSpeed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'A webserver change is already running; or, for an edge server, PHP hosting projects have a site password, which only nginx-proxy applies to them: problems code `site_password_not_enforced` with the `projects`', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function setProxyServer(Request $request): JsonResponse
    {
        /** @var array{proxy_server: string, serial_number?: ?string} $params */
        $params = $request->validate([
            'proxy_server' => 'required|string',
            'serial_number' => 'nullable|string',
        ]);
        if (! in_array($params['proxy_server'], ProxyServer::CHOICES, true)) {
            throw ValidationException::withMessages(['proxy_server' => 'Invalid value']);
        }

        $proxyServer = $params['proxy_server'];
        $serialNumber = self::serialNumberFor($proxyServer, $params['serial_number'] ?? null);
        $system = app(System::class);

        if ($system->isChangeWebserverScriptRunning()) {
            return new JsonResponse(['message' => 'Change webserver script is already running'], 409);
        }

        if ($serialNumber === null && $system->isProxyServerActive($proxyServer)) {
            self::refuseIfASwitchStartedMeanwhile($system);

            return new JsonResponse([
                'message' => "Proxy server '{$proxyServer}' is already active; nothing was changed",
                'data' => $system->getLatestChangeWebserverInfo(),
            ]);
        }

        if (ProxyServer::isEdge($proxyServer)) {
            $protected = SitePasswordProtection::phpProjectsWithPassword();
            if ($protected !== []) {
                return Refusal::json(409, 'proxy_server', SitePasswordProtection::NOT_ENFORCED, 'An edge server serves PHP '
                    .'hosting sites itself and does not apply site passwords, so these sites would answer without '
                    .'one: '.implode(', ', $protected).'. Remove their site passwords first, or keep nginx-proxy.',
                    null, ['projects' => $protected]);
            }
            $restricted = SiteIpAccess::phpProjectsWithRules();
            if ($restricted !== []) {
                return Refusal::json(409, 'proxy_server', SiteIpAccess::NOT_ENFORCED, 'An edge server serves PHP '
                    .'hosting sites itself and does not apply IP access rules, so these sites would answer every '
                    .'address: '.implode(', ', $restricted).'. Remove their IP access rules first, or keep nginx-proxy.',
                    null, ['projects' => $restricted]);
            }
        }

        if ($serialNumber !== null) {
            (new Litespeed($system))->validateSerialNumberForConfig($serialNumber);
        }

        self::startUnderVhostLock(static function () use ($system, $proxyServer, $serialNumber): void {
            $system->runChangeProxyServerScript($proxyServer, $serialNumber);
        });

        return new JsonResponse(['data' => $system->getLatestChangeWebserverInfo()]);
    }

    #[OA\Put(
        path: '/system/php-webserver',
        summary: 'Choose the PHP webserver',
        description: 'Chooses what serves PHP hosting sites behind the proxy server (nginx-proxy, which never changes, so '
            .'Docker projects and the panel keep their routing): `account` keeps Apache inside each account container; '
            .'apache, nginx, litespeed or openlitespeed run one shared webserver on 127.0.0.1:8098 that serves every PHP '
            .'site from the account files, with PHP (php-fpm, or lsphp for the LiteSpeed family) in the account '
            .'container. The switch rebuilds every project and runs in the background; read how it ended from '
            .'`latest_webserver_change` in GET /system/info.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['php_webserver'],
            properties: [
                new OA\Property(
                    property: 'php_webserver',
                    type: 'string',
                    enum: PhpServer::CHOICES,
                    description: '`account` (Apache in each account container, the default), apache, nginx, litespeed or openlitespeed.',
                ),
                new OA\Property(property: 'serial_number', type: 'string', nullable: true, description: 'LiteSpeed only: its serial number; without one LiteSpeed starts on its trial.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'The switch has started; or, when that PHP webserver already serves PHP sites, nothing is run and `data` is the latest change run', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string', description: 'Only when that PHP webserver is already active'),
                    new OA\Property(property: 'data', type: 'object', nullable: true),
                ],
            )),
            new OA\Response(response: 422, description: 'An unknown PHP webserver, a serial number for anything but LiteSpeed, or a proxy server switch that did not finish (choose the proxy server again first)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'A webserver change is already running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function setPhpWebserver(Request $request): JsonResponse
    {
        /** @var array{php_webserver: string, serial_number?: ?string} $params */
        $params = $request->validate([
            'php_webserver' => 'required|string',
            'serial_number' => 'nullable|string',
        ]);
        if (! in_array($params['php_webserver'], PhpServer::CHOICES, true)) {
            throw ValidationException::withMessages(['php_webserver' => 'Invalid value']);
        }
        self::refusePhpWebserverInEdgeMode(app(System::class), 'php_webserver');

        return $this->switchPhpWebserver(
            $params['php_webserver'],
            $params['serial_number'] ?? null,
            "PHP webserver '{$params['php_webserver']}' is already active; nothing was changed",
        );
    }

    #[OA\Put(
        path: '/system/change-webserver',
        summary: 'Change the webserver that serves PHP sites (deprecated: PUT /system/php-webserver)',
        description: 'The earlier spelling of PUT /system/php-webserver, kept for existing clients: `new_webserver` is '
            .'the PHP webserver, and `nginx-proxy` is accepted for `account`. The proxy server stays nginx-proxy '
            .'whatever is chosen.',
        deprecated: true,
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['new_webserver'],
            properties: [
                new OA\Property(
                    property: 'new_webserver',
                    type: 'string',
                    enum: ['nginx-proxy', ...PhpServer::CHOICES],
                    description: 'The PHP webserver; `nginx-proxy` and `account` both mean Apache in each account container (the default).',
                    x: ['mcp-description' => 'The PHP webserver: nginx-proxy/account (Apache per account, default), apache, nginx, litespeed or openlitespeed.'],
                ),
                new OA\Property(property: 'serial_number', type: 'string', nullable: true, description: 'LiteSpeed only: its serial number.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'As PUT /system/php-webserver', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string', description: 'Only when the requested webserver is already active'),
                    new OA\Property(property: 'data', type: 'object', nullable: true),
                ],
            )),
            new OA\Response(response: 422, description: 'An unknown webserver, or a serial number for anything but LiteSpeed', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'A webserver change is already running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function changeWebserver(Request $request): JsonResponse
    {
        /** @var array{new_webserver: string, serial_number?: ?string} $params */
        $params = $request->validate([
            'new_webserver' => 'required|string',
            'serial_number' => 'nullable|string',
        ]);
        self::refusePhpWebserverInEdgeMode(app(System::class), 'new_webserver');
        $phpWebserver = $params['new_webserver'] === 'nginx-proxy' ? PhpServer::ACCOUNT : $params['new_webserver'];
        if (! in_array($phpWebserver, PhpServer::CHOICES, true)) {
            throw ValidationException::withMessages(['new_webserver' => 'Invalid value']);
        }
        $named = $phpWebserver === PhpServer::ACCOUNT ? 'nginx-proxy' : $phpWebserver;

        return $this->switchPhpWebserver(
            $phpWebserver,
            $params['serial_number'] ?? null,
            "Webserver '{$named}' is already active; nothing was changed",
        );
    }

    /**
     * Reading what is active takes several docker calls. A switch to another target that started in that time (two
     * requests at once) is about to change what was just read as active: "already active, nothing was
     * changed" with that switch's run in `data` told the caller its target stays, while the host was switched away
     * from it. It gets the 409 a request that finds a switch running gets.
     */
    private static function refuseIfASwitchStartedMeanwhile(System $system): void
    {
        if ($system->isChangeWebserverScriptRunning()) {
            throw new ConflictHttpException('Change webserver script is already running');
        }
    }

    /**
     * Runs `webserver.sh --php-webserver` in the background, unless a change is running (409) or that PHP webserver
     * already serves PHP sites behind nginx-proxy (nothing to rebuild). The proxy server never changes.
     *
     * @throws ValidationException
     */
    private function switchPhpWebserver(string $phpWebserver, ?string $serialNumber, string $alreadyActive): JsonResponse
    {
        $serialNumber = self::serialNumberFor($phpWebserver, $serialNumber);
        $system = app(System::class);

        if ($system->isChangeWebserverScriptRunning()) {
            return new JsonResponse(['message' => 'Change webserver script is already running'], 409);
        }

        if ($serialNumber === null && $system->isWebserverActive($phpWebserver)) {
            self::refuseIfASwitchStartedMeanwhile($system);

            return new JsonResponse([
                'message' => $alreadyActive,
                'data' => $system->getLatestChangeWebserverInfo(),
            ]);
        }

        if ($serialNumber !== null) {
            (new Litespeed($system))->validateSerialNumberForConfig($serialNumber);
        }

        self::startUnderVhostLock(static function () use ($system, $phpWebserver, $serialNumber): void {
            $system->runChangeWebserverScript($phpWebserver, $serialNumber);
        });

        return new JsonResponse(['data' => $system->getLatestChangeWebserverInfo()]);
    }

    /** A domain create checks for a switch under the vhost lock, so no switch starts between its check and its reload. */
    private static function startUnderVhostLock(callable $start): void
    {
        VhostLock::run($start);
    }

    /**
     * An edge server is both the front on 80/443 and the PHP webserver: there is no separate PHP webserver to choose,
     * and the message says how to get one back.
     *
     * @throws ValidationException
     */
    private static function refusePhpWebserverInEdgeMode(System $system, string $field): void
    {
        $webserver = $system->webserver();
        if (! $webserver->isEdge()) {
            // Half-way through a proxy-server switch the links already read as nginx-proxy in front while the edge
            // server still holds 80/443, and a PHP webserver switch started there fails along with its rollback.
            // Choosing the proxy server again completes the switch.
            $problem = $webserver->topologyProblem();
            if ($problem !== null) {
                throw ValidationException::withMessages([$field => [
                    "A proxy server switch did not finish: {$problem}. Choose the proxy server "
                    ."'{$webserver->proxyServer()}' again first, which completes it.",
                ]]);
            }

            return;
        }
        $proxyServer = $webserver->proxyServer();

        throw ValidationException::withMessages([$field => [
            "The proxy server is '{$proxyServer}': in edge mode the PHP webserver is the edge server itself. "
            .'Choose nginx-proxy as the proxy server first, which makes it the shared PHP webserver behind nginx-proxy.',
        ]]);
    }

    /** @throws ValidationException when a serial number is sent for anything but LiteSpeed */
    private static function serialNumberFor(string $webserver, ?string $serialNumber): ?string
    {
        $serialNumber = ! empty($serialNumber) && trim($serialNumber) !== '' ? trim($serialNumber) : null;

        if ($serialNumber !== null && $webserver !== 'litespeed') {
            throw ValidationException::withMessages([
                'serial_number' => 'Serial number is only supported when switching to LiteSpeed',
            ]);
        }

        return $serialNumber;
    }

    #[OA\Put(
        path: '/system/reset-webserver-panel-password',
        summary: 'Reset the webserver panel password',
        description: 'LiteSpeed and OpenLiteSpeed only. On the nginx-proxy webserver every engine runs today this answers 422, because only (Open)LiteSpeed implements a panel password.',
        x: ['mcp-description' => '(Open)LiteSpeed only; answers 422 on nginx-proxy.'],
        security: [['bearerAuth' => []]],
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'New password', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'new_password', type: 'string'),
                ])],
            )),
        ],
    )]
    public function resetWebserverPanelPassword(): JsonResponse
    {
        // Mid-switch the configured (Open)LiteSpeed is being stopped or not there yet, and its admin command would
        // answer with the shell's stderr, host paths included.
        ProjectCreator::refuseWhileWebserverSwitches();
        $system = new System;
        $webserver = $system->webserver();

        try {
            $newPassword = $webserver->resetWebPanelPassword();
        } catch (DockerErrorException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 502);
        } catch (\Exception $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }

        return new JsonResponse([
            'data' => [
                'new_password' => $newPassword,
            ],
        ]);
    }

    #[OA\Put(
        path: '/system/webserver-config',
        summary: 'Update webserver configuration',
        description: 'LiteSpeed only. On the nginx-proxy webserver every engine runs today, and on OpenLiteSpeed, which has no serial number, this answers 422, because only LiteSpeed implements a panel config.',
        x: ['mcp-description' => 'LiteSpeed only; answers 422 on nginx-proxy and OpenLiteSpeed.'],
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['serial_number'],
            properties: [new OA\Property(property: 'serial_number', type: 'string')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Config updated', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
        ],
    )]
    public function updateWebserverConfig(Request $request): JsonResponse
    {
        /**
         * @var array{serial_number: string}
         */
        $params = $request->validate([
            'serial_number' => 'required|string',
        ]);
        ProjectCreator::refuseWhileWebserverSwitches();

        $system = new System;
        $webserver = $system->webserver();

        try {
            foreach ($params as $name => $value) {
                $webserver->updateConfig($name, $value);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (DockerErrorException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 502);
        } catch (\Exception $e) {
            // The 422 every other refusal of this API answers with: `errors` and `problems` on the field.
            throw ProblemException::one('serial_number', self::WEBSERVER_CONFIG_UNSUPPORTED, $e->getMessage());
        }

        return new JsonResponse([
            'data' => $params,
        ]);
    }

    #[OA\Get(
        path: '/system/exim-config',
        summary: 'Get Exim mail server configuration',
        description: 'A stored password or API token (sendgrid_api_token, mailchannels_password, amazon_ses_smtp_password, smtp_password) is never returned: '
            .'it is null, and `<field>_set` says whether one is stored. Sending this answer back to PUT keeps them; PUT `clear_secrets` clears one. smtp_implicit_tls is a boolean.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        responses: [
            new OA\Response(response: 200, description: 'Exim config', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
        ],
    )]
    public function getEximConfig(): JsonResponse
    {
        return new JsonResponse([
            'data' => EximConfigSecrets::masked(Setting::getEximConfig()),
        ]);
    }

    #[OA\Put(
        path: '/system/exim-config',
        summary: 'Update Exim mail server configuration',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            description: 'Fields are merged into the stored config; one that is absent keeps its value, one sent as null or "" clears it. '
                .'A password or API token (sendgrid_api_token, mailchannels_password, amazon_ses_smtp_password, smtp_password) sent as null or "" '
                .'keeps its stored value, so the GET answer can be sent back unchanged; name it in `clear_secrets` to clear it. '
                .'A password or API token may be a `vault:<key>`; a username (mailchannels_username, amazon_ses_smtp_username, '
                .'smtp_username) is not a secret, and a `vault:` reference sent for one is refused with 422.',
            properties: [
                new OA\Property(property: 'smarthost_provider', type: 'string', nullable: true),
                new OA\Property(property: 'sendgrid_api_token', type: 'string', nullable: true),
                new OA\Property(property: 'mailchannels_username', type: 'string', nullable: true, description: 'The username itself; a `vault:` reference is refused, since a username is not a secret.'),
                new OA\Property(property: 'mailchannels_password', type: 'string', nullable: true),
                new OA\Property(property: 'amazon_ses_smtp_endpoint', type: 'string', nullable: true),
                new OA\Property(property: 'amazon_ses_starttls_port', type: 'string', nullable: true),
                new OA\Property(property: 'amazon_ses_smtp_username', type: 'string', nullable: true, description: 'The username itself; a `vault:` reference is refused, since a username is not a secret.'),
                new OA\Property(property: 'amazon_ses_smtp_password', type: 'string', nullable: true),
                new OA\Property(property: 'smtp_host', type: 'string', nullable: true),
                new OA\Property(property: 'smtp_port', type: 'string', nullable: true),
                new OA\Property(property: 'smtp_username', type: 'string', nullable: true, description: 'The username itself; a `vault:` reference is refused, since a username is not a secret.'),
                new OA\Property(property: 'smtp_password', type: 'string', nullable: true),
                new OA\Property(property: 'smtp_implicit_tls', type: 'boolean', nullable: true),
                new OA\Property(property: 'sender_domain', type: 'string', nullable: true),
                new OA\Property(property: 'sendgrid_api_token_set', type: 'boolean', nullable: true, description: 'Ignored: the flag GET answers, accepted so that answer can be sent back as it is.'),
                new OA\Property(property: 'mailchannels_password_set', type: 'boolean', nullable: true, description: 'Ignored: the flag GET answers, accepted so that answer can be sent back as it is.'),
                new OA\Property(property: 'amazon_ses_smtp_password_set', type: 'boolean', nullable: true, description: 'Ignored: the flag GET answers, accepted so that answer can be sent back as it is.'),
                new OA\Property(property: 'smtp_password_set', type: 'boolean', nullable: true, description: 'Ignored: the flag GET answers, accepted so that answer can be sent back as it is.'),
                new OA\Property(
                    property: 'clear_secrets',
                    type: 'array',
                    items: new OA\Items(type: 'string', enum: EximConfigSecrets::HIDDEN_FIELDS),
                    nullable: true,
                    description: 'Stored passwords or API tokens to clear.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Config updated: the saved fields as stored. A save with no field (`{}`) changes nothing and answers the whole stored config, as GET does', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 409, description: 'exim_config_busy: another mail configuration change was still being applied after 30 seconds; nothing was saved', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error: a host that is not a hostname or an IP, a relay host on loopback, link-local or the unspecified address, a port that is not 1-65535 or is one of the engine\'s own, a `vault:` reference for a username or a username with a colon', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function updateEximConfig(EximConfigUpdateRequest $request, System $system): JsonResponse
    {
        $saved = $system->exim()->updateEximConfig($request->config());

        return new JsonResponse([
            'data' => self::eximConfigAnswer($saved, $request->sentCredentials()),
        ]);
    }

    /**
     * The saved fields as stored, with each credential as the caller sent it, so a `vault:<key>` is answered as the
     * reference and never as its secret.
     *
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $sent
     * @return array<string, mixed>
     */
    private static function eximConfigAnswer(array $stored, array $sent): array
    {
        return array_replace($stored, array_intersect_key($sent, $stored));
    }

    #[OA\Post(
        path: '/system/exim-send-test-email',
        summary: 'Send a test email via Exim',
        description: 'exit_code 0 only means Exim accepted the message. status says what happened to it: delivered, delivered_unencrypted (delivered in plain text after STARTTLS to the relay failed, the TLS failure in reason), discarded (dropped on purpose, as mail to the name the engine sends as is: nobody received it), deferred (still queued; Exim retries it), failed (bounced, or the relay refused the login: reason is its 5xx answer), not_sent (Exim did not take it) or unknown; reason is the Exim log line for a discard, a deferral or a bounce. '
            .'A `config` is used for this send only: it is merged over the stored mail config and applied for the send, and the stored config is applied again afterwards; nothing is saved. Omit it to test the settings already stored. '
            .'A relay on loopback, link-local or the unspecified address, or on one of the engine\'s own ports, is refused, and a peer that does not answer as an SMTP server is not quoted.',
        security: [['bearerAuth' => []]],
        tags: ['System'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['email'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email'),
                new OA\Property(property: 'config', type: 'object', nullable: true, description: 'Used for this send only, merged over the stored mail config, which is applied again afterwards; a field left out takes its stored value, and so does a password or API token sent as null. Nothing is saved.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Test email result', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 422, description: 'Validation error: the recipient, or a config value PUT /system/exim-config refuses', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function sendTestEmail(EximTestEmailSendRequest $request): JsonResponse
    {
        /**
         * @var array{
         *   email: string,
         *   config?: array
         * } $params
         */
        $params = $request->validated();

        $exim = (new System)->exim();
        $config = $params['config'] ?? null;
        $result = is_array($config) && $config !== [] ? $exim->sendTestEmailThrough($params['email'], $config) : $exim->sendTestEmail($params['email']);

        return new JsonResponse([
            'data' => $result,
        ]);
    }

    public function updateNetworkConfig(Request $request): JsonResponse
    {
        /**
         * @var array{
         *   default_ipv4?: ?string,
         *   default_ipv6?: ?string,
         * }
         */
        $params = $request->validate([
            'default_ipv4' => 'nullable|ip|ipv4',
            'default_ipv6' => ['nullable', 'ip', 'ipv6', 'not_regex:/^fe[89ab]/i'],
        ]);

        $system = new System;

        if (! empty($params['default_ipv4'])) {
            Setting::set('default_ipv4', $params['default_ipv4']);
        }
        if (array_key_exists('default_ipv6', $params)) {
            Setting::set('default_ipv6', $params['default_ipv6'] ?? '');
        }

        $reloaded = $system->rebuildDomains();

        $response = $this->info();

        return $response->setData([...(array) $response->getData(true), 'reload_pending' => ! $reloaded]);
    }

    public function listIpv4NatMaps(): JsonResponse
    {
        return new JsonResponse([
            'data' => Ipv4NatMap::all(),
        ]);
    }

    public function upsertIpv4NatMap(Ipv4NatMapUpsertRequest $request): JsonResponse
    {
        /**
         * @var array{
         *   local_ip: string,
         *   public_ip: string,
         * }
         */
        $params = $request->validated();

        $map = Ipv4NatMap::upsertMap($params['local_ip'], $params['public_ip']);

        $system = new System;
        $reloaded = $system->rebuildDomains();

        return new JsonResponse([
            'data' => $map,
            'reload_pending' => ! $reloaded,
        ]);
    }

    public function deleteIpv4NatMap(int $id): JsonResponse
    {
        $map = Ipv4NatMap::findOrFail($id);
        $map->delete();

        $system = new System;
        $reloaded = $system->rebuildDomains();

        return new JsonResponse([
            'data' => $map,
            'reload_pending' => ! $reloaded,
        ]);
    }

    public function rebuildIpv4NatMaps(Request $request): JsonResponse
    {
        /**
         * @var array{
         *   lookup_url?: ?string,
         *   replace_default_ipv4?: ?bool,
         * }
         */
        $params = $request->validate([
            'lookup_url' => 'nullable|string|url',
            'replace_default_ipv4' => 'nullable|boolean',
        ]);

        $lookupUrl = $params['lookup_url'] ?? Network::DEFAULT_IPV4_NAT_LOOKUP_URL;
        $replaceDefaultIpv4 = ! empty($params['replace_default_ipv4']);

        $result = (new System)->network()->rebuildIpv4NatMaps($lookupUrl, $replaceDefaultIpv4);

        $system = new System;
        $reloaded = $system->rebuildDomains();

        return new JsonResponse([
            'data' => $result,
            'reload_pending' => ! $reloaded,
        ]);
    }
}
