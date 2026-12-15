<?php

namespace App\Http\Controllers\User;

use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\TunnelStoreRequest;
use App\Http\Resources\TunnelCollection;
use App\Http\Resources\TunnelResource;
use App\Integrations\Tunnels\PanelAlphaConnect;
use App\Integrations\Tunnels\TunnelManager;
use App\Lib\Apis\Cloudflare\CloudflareException;
use App\Lib\Apis\Cloudflare\CloudflareFailure;
use App\Lib\Apis\PanelAlpha\PanelAlphaException;
use App\Lib\Domains\TunnelReachability;
use App\Models\Domain;
use App\Models\Tunnel;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\Migration\PreviewTunnel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * Public hostnames a domain can also be reached at, without touching DNS.
 *
 * The work is {@see TunnelManager}'s, exactly as it is for the
 * `domain:tunnel:*` console commands -- both call the same guard and the same
 * creator, so a rule added in one place holds for both.
 */
class TunnelController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/domains/{domain}/tunnels',
        summary: "List a domain's public tunnel hostnames",
        description: 'Every tunnel the domain answers to. A tunnel whose engine lifetime (`valid_until`) '
            .'has passed is omitted, whether or not the engine has removed it yet, so a client never serves '
            .'an address past its lifetime. `valid_until` is the lifetime this engine was asked to enforce '
            .'with `ttl_minutes`; it is null for a tunnel the engine does not expire, even one the proxy '
            .'gave its own expiry in `details.valid_until`. `purpose` comes back top-level too.',
        security: [['bearerAuth' => []]],
        tags: ['Tunnels'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of tunnels', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Tunnel'))],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * List the tunnels attached to one domain, without the ones whose lifetime
     * has passed. The expiry job removes those rows within minutes; hiding them
     * here keeps a client from serving an address the job has not reached yet.
     */
    public function index(string $username, string $domain): TunnelCollection
    {
        [, $domainModel] = $this->resolve($username, $domain);

        $tunnels = Tunnel::query()
            ->where('domain_id', $domainModel->id)
            ->orderBy('hostname')
            ->get()
            ->filter(static fn (Tunnel $tunnel): bool => ! $tunnel->isExpired())
            ->values();

        return new TunnelCollection($tunnels);
    }

    #[OA\Post(
        path: '/projects/{username}/domains/{domain}/tunnels',
        summary: 'Attach a public tunnel hostname to a domain',
        description: 'Registers a public hostname that reaches this domain without any DNS record of your own. '
            .'The `panelalpha` provider allocates a name under panelalpha.online through the licensing proxy '
            .'-- the way to give an application a public address with a trusted certificate on an engine with '
            .'no DNS of its own. The proxy forwards each name with itself as `Host`, and the domain\'s site '
            .'answers to it. Attach the project\'s own name to the project domain of the same name. A project '
            .'may also add a few sibling names beside it, such as `api-<name>.panelalpha.online`, for an '
            .'application that routes by Host to fixed extra names; the application has to accept those names, '
            .'so its prefixes must be configurable. Nested names such as `api.<name>.panelalpha.online` are '
            .'not available: an application that needs them needs a domain of the customer\'s own plus addon '
            .'domains. Labels are first come, first served across '
            .'the fleet, so a name in use is refused; deleting the tunnel releases it again. `cloudflare` '
            .'puts a CNAME in a zone the project\'s own '
            .'API token controls, so it fits a custom domain; set the token first with PUT '
            .'/projects/{username}/settings/cloudflare-api-token. The hostname\'s zone is looked up before the '
            .'project\'s tunnel is created or started. A token Cloudflare does not accept answers 422 '
            .'`cloudflare_token_invalid`; one missing a permission answers 422 `cloudflare_permission_denied` '
            .'naming it (Account · Cloudflare Tunnel · Edit, Zone · Zone · Read or Zone · DNS · Edit); any other '
            .'refusal 422 `cloudflare_request_refused` with Cloudflare\'s message; a rate limit 503 '
            .'`cloudflare_rate_limited` and an outage 502 `cloudflare_unavailable`, both worth retrying later. '
            .'Omit `hostname` with the `panelalpha` '
            .'provider and the engine allocates a free `preview-<8 random [a-z0-9]>` label under '
            .'panelalpha.online; it draws a new label when one is taken, and answers 409 '
            .'`tunnel_hostname_unavailable` when five labels in a row are. `purpose` separates a '
            .'long-lived address (`default`) from one a preview opens (`preview`); `ttl_minutes` gives '
            .'either a lifetime the engine enforces -- returned as `valid_until`, and stored under '
            .'`details.expires_at` -- 24 hours for a `preview` tunnel that does not name one. The proxy\'s '
            .'own `details.valid_until` is a separate value the engine does not act on. An expired tunnel '
            .'is removed by the engine and never returned by GET.',
        security: [['bearerAuth' => []]],
        tags: ['Tunnels'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'hostname',
                    type: 'string',
                    description: 'The public hostname to attach. For the panelalpha provider it must be a '
                        .'single label under panelalpha.online: the name of the domain it is attached to, '
                        .'or a sibling of it such as `api-<name>.panelalpha.online`. Omit it with '
                        .'panelalpha and the engine allocates a `preview-<8>` label. Required for cloudflare.',
                    example: 'my-shop.panelalpha.online'
                ),
                new OA\Property(
                    property: 'provider',
                    type: 'string',
                    enum: ['cloudflare', 'panelalpha'],
                    description: 'Defaults to panelalpha.',
                    example: 'panelalpha'
                ),
                new OA\Property(
                    property: 'purpose',
                    type: 'string',
                    enum: ['default', 'preview'],
                    description: 'What the address is for. Defaults to default. A panelalpha preview reaches '
                        .'the site as its domain, so WordPress answers instead of redirecting; the proxy swaps '
                        .'the preview name back into links, redirects and cookies.',
                    example: 'preview'
                ),
                new OA\Property(
                    property: 'ttl_minutes',
                    type: 'integer',
                    description: 'Minutes until the engine removes the tunnel. Omit it and a preview '
                        .'tunnel lasts 1440 minutes (24 h); a default tunnel then never expires.',
                    minimum: 5,
                    maximum: 43200,
                    example: 1440
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Tunnel created', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', ref: '#/components/schemas/Tunnel'),
                new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string'), description: 'Present when the tunnel will not answer as created, such as a PanelAlpha Online tunnel to a private address'),
            ])),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'No free preview hostname was allocated', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'code', type: 'string', example: 'tunnel_hostname_unavailable'),
                ],
            )),
            new OA\Response(response: 422, description: 'Validation error, or a Cloudflare token that is invalid, lacks a permission or was refused', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 502, description: 'Cloudflare failed or could not be reached', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'code', type: 'string', example: 'cloudflare_unavailable'),
                ],
            )),
            new OA\Response(response: 503, description: 'Cloudflare is rate-limiting the project token', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'code', type: 'string', example: 'cloudflare_rate_limited'),
                ],
            )),
        ],
    )]
    /**
     * Attach a public tunnel hostname to a domain.
     */
    public function store(string $username, string $domain, TunnelStoreRequest $request): JsonResponse
    {
        [$user, $domainModel] = $this->resolve($username, $domain);

        $validated = $request->validated();
        $provider = (string) ($validated['provider'] ?? Tunnel::PROVIDER_PANELALPHA);
        $purpose = (string) ($validated['purpose'] ?? Tunnel::PURPOSE_DEFAULT);
        $hostname = trim((string) ($validated['hostname'] ?? ''));
        $ttlMinutes = isset($validated['ttl_minutes']) ? (int) $validated['ttl_minutes'] : null;
        $expiresAt = $this->expiresAt($purpose, $ttlMinutes);
        if ($hostname !== '' && strtolower(trim($provider)) === Tunnel::PROVIDER_PANELALPHA) {
            self::refuseForeignLabel($domainModel, $hostname);
        }

        try {
            $tunnel = $hostname === ''
                ? TunnelManager::createAllocatedTunnel($user, $domainModel, $purpose, $expiresAt)
                : TunnelManager::createTunnel($user, $domainModel, $hostname, $provider, $purpose, $expiresAt);
        } catch (CloudflareException|PanelAlphaException $e) {
            // A refused hostname or an unusable provider is the caller's input,
            // not a server fault.
            throw ValidationException::withMessages(['hostname' => $e->getMessage()]);
        } catch (CloudflareFailure $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'code' => $e->problemCode], $e->httpStatus);
        }

        $warnings = TunnelReachability::warnings($tunnel);
        $resource = new TunnelResource($tunnel);

        return ($warnings === [] ? $resource : $resource->additional(['warnings' => $warnings]))->response()->setStatusCode(201);
    }

    /**
     * Labels are first come, first served, so a project naming another one's label would take its address: only the
     * domain's own label and siblings of it (`api-<label>`) are accepted. A domain outside panelalpha.online is
     * written as one label, dots as dashes. A hostname that is not one label is left to the provider check.
     *
     * @throws ValidationException
     */
    private static function refuseForeignLabel(Domain $domain, string $hostname): void
    {
        $label = PanelAlphaConnect::pathFromHostname($hostname);
        if ($label === null) {
            return;
        }
        $name = strtolower((string) $domain->domain);
        $own = PanelAlphaConnect::pathFromHostname($name) ?? PreviewTunnel::label($name);
        if ($own === '' || $label === $own || (strlen($label) > strlen($own) + 1 && str_ends_with($label, '-'.$own))) {
            return;
        }

        $parent = PanelAlphaConnect::PARENT_DOMAIN;
        throw ValidationException::withMessages([
            'hostname' => "{$label}.{$parent} is not a name of {$domain->domain}: use {$own}.{$parent} or a sibling of it "
                ."such as api-{$own}.{$parent}, or omit hostname to get a preview name.",
        ]);
    }

    /**
     * The engine lifetime the request asked for, or null for one that never
     * expires. A preview tunnel with no explicit ttl gets the default day.
     */
    private function expiresAt(string $purpose, ?int $ttlMinutes): ?Carbon
    {
        if ($ttlMinutes === null && $purpose !== Tunnel::PURPOSE_PREVIEW) {
            return null;
        }

        return now()->utc()->addMinutes($ttlMinutes ?? Tunnel::DEFAULT_PREVIEW_TTL_MINUTES);
    }

    #[OA\Delete(
        path: '/projects/{username}/domains/{domain}/tunnels/{hostname}',
        summary: 'Remove a public tunnel hostname',
        description: 'Cloudflare tunnels lose their DNS record and ingress rule. A PanelAlpha Online hostname '
            .'is released here and at the proxy, so the label can be taken again. A remote delete that fails '
            .'is logged rather than raised: the local row goes either way, and the registration then expires '
            .'on its own. '
            .'The hostname\'s registration is gone for good; this cannot be undone. Ask the operator to confirm '
            .'first. The PanelAlpha Online name a domain is itself called by is the address its site answers on: '
            .'it is removed only with `confirm` true, else the call is refused with 422 `confirm_required`.',
        security: [['bearerAuth' => []]],
        tags: ['Tunnels'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'domain', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'hostname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(
                name: 'confirm',
                description: 'True once the operator agreed. Needed to remove the PanelAlpha Online name the domain itself is called by, which takes its site off the internet.',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Tunnel removed', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'success', type: 'boolean', example: true)],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Removal failed, or `confirm_required` for the name the domain itself is called by', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * Remove a public tunnel hostname.
     */
    public function destroy(Request $request, string $username, string $domain, string $hostname): JsonResponse
    {
        [$user, $domainModel] = $this->resolve($username, $domain);

        $tunnel = Tunnel::findByHostname(strtolower(trim($hostname)));
        if (! $tunnel
            || (int) $tunnel->user_id !== (int) $user->id
            || (int) $tunnel->domain_id !== (int) $domainModel->id
        ) {
            abort(new JsonResponse(['message' => 'Tunnel not found'], 404));
        }
        self::refuseUnconfirmedSiteAddress($request, $domainModel, $tunnel);

        try {
            TunnelManager::removeTunnel($user, $tunnel);
        } catch (CloudflareException|PanelAlphaException $e) {
            throw ValidationException::withMessages(['hostname' => $e->getMessage()]);
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * The name the domain is itself called by carries its site: without it the edge stops forwarding there, and
     * nothing on the engine brings it back.
     *
     * @throws ProblemException 422 confirm_required
     */
    private static function refuseUnconfirmedSiteAddress(Request $request, Domain $domain, Tunnel $tunnel): void
    {
        if ($request->boolean('confirm')
            || $tunnel->purpose() !== Tunnel::PURPOSE_DEFAULT
            || ! PanelAlphaConnect::servesItsOwnPublicName((string) $domain->domain, (string) $tunnel->hostname, (string) $tunnel->provider)
        ) {
            return;
        }

        throw ProblemException::one(
            'confirm',
            'confirm_required',
            "'{$tunnel->hostname}' is the address '{$domain->domain}' answers on: removing it takes the site off the "
            .'internet. Send confirm: true once the operator agreed.',
        );
    }

    /**
     * The project and one of its domains, or a 404 that says which was missing.
     *
     * @return array{0: User, 1: Domain}
     */
    private function resolve(string $username, string $domain): array
    {
        $user = $this->projectOr404($username);

        $domainModel = Domain::findByNameOrAlias(strtolower(trim($domain)));
        if (! $domainModel || (int) $domainModel->user_id !== (int) $user->id) {
            abort(new JsonResponse(['message' => 'Domain not found'], 404));
        }

        return [$user, $domainModel];
    }
}
