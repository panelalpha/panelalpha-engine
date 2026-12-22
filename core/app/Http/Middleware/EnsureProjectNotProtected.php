<?php

namespace App\Http\Middleware;

use App\Auth\ApiSurface;
use App\Auth\ProjectFields;
use App\Auth\RequestToken;
use App\Auth\SystemProjects;
use App\Http\Responses\Refusal;
use App\Lib\Domains\HttpsPorts;
use App\Lib\Project\WorkloadChange;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\ContainerOperations;
use App\System\Project\Settings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The `protected` project setting: while it is on, a call made with an API or
 * MCP token may not delete, stop or redeploy that project.
 *
 * Only a token is refused. The operator's own `pae` commands dispatch routes
 * in-process with no token, and a deploy hook delivery carries none either, so
 * neither reaches this middleware. A token may therefore not make or rotate a
 * deploy hook either: the secret it gets back would sign a delivery itself.
 */
class EnsureProjectNotProtected
{
    /** The stable code a refusal carries, beside the message. */
    public const CODE = 'project_protected';

    /**
     * Project-level compose actions that leave the app down or restart it. A
     * pull recreates every service whose image changed.
     */
    private const STOPPING_ACTIONS = ['stop', 'down', 'restart', 'pull'];

    private const UPDATE_DOMAIN = 'PUT /projects/{username}/domains/{domain}';

    /** Service-level docker actions that stop the app. */
    private const STOPPING_SERVICE_ACTIONS = ['stop', 'restart'];

    /**
     * Operations refused for a protected project, by the key ApiSurface::keyFor()
     * produces. Some are refused in one mode only -- a container `up`, an
     * `apply: none`, a push whose target is another project -- and
     * actsOnProject() tells those apart.
     *
     * @var list<string>
     */
    private const REFUSED = [
        'DELETE /projects/{username}',
        'PUT /projects/{username}',
        'PUT /projects/{username}/suspend',
        'POST /projects/{username}/rebuild',
        'POST /projects/{username}/deploy-archive',
        'POST /projects/{username}/source',
        'PUT /projects/{username}/source',
        'POST /projects/{username}/git/pull',
        'POST /projects/{username}/git/push',
        'PUT /projects/{username}/git/change-branch',
        'POST /projects/{username}/git/revert',
        'POST /projects/{username}/git/connect',
        'POST /projects/{username}/git/disconnect',
        'PUT /projects/{username}/git/update-credentials',
        'POST /projects/{username}/git/deploy-key',
        'DELETE /projects/{username}/git/deploy-key',
        'PUT /projects/{username}/env-vars',
        'POST /projects/{username}/containers/action',
        'POST /projects/{username}/containers/{service}/action',
        self::UPDATE_DOMAIN,
        'DELETE /projects/{username}/domains/{domain}',
        'POST /projects/{username}/git/deploy-hook',
        'POST /projects/{username}/git/deploy-hook/rotate',
        'DELETE /projects/{username}/git/deploy-hook',
        'POST /projects/{username}/push',
        'POST /projects/{username}/backups/{id}/restore',
        'PUT /projects/{username}/settings/{key}',
    ];

    public function handle(Request $request, Closure $next): mixed
    {
        if (RequestToken::of($request) === null) {
            return $next($request);
        }

        $operation = ApiSurface::keyFor($request->route(), $request->method());
        $username = $this->protectedTarget($request, $operation);

        return $username === null ? $next($request) : $this->refuse($username);
    }

    /**
     * The protected project this request acts on, or null when it acts on none,
     * or on one that is not protected.
     */
    private function protectedTarget(Request $request, ?string $operation): ?string
    {
        if ($operation === null || ! in_array($operation, self::REFUSED, true)) {
            return null;
        }

        foreach ($this->targets($request, $operation) as $username) {
            $user = User::findByUsername($username);
            if ($user?->isProtected() === true && ! $this->movesItself($request, $operation, $user)) {
                return $username;
            }
        }

        return null;
    }

    /**
     * A system project moves its own address with the token its API access holds, as the PanelAlpha panel does when its
     * URL changes: no other token, an unscoped one included, may. A project protected without being a system one is
     * refused its own token too, since that setting is there to hold it.
     */
    private function movesItself(Request $request, string $operation, User $user): bool
    {
        return $operation === self::UPDATE_DOMAIN
            && $user->isSystem()
            && strcasecmp((string) SystemProjects::forRequest($request)->own(), (string) $user->username) === 0;
    }

    /**
     * The projects the request acts on: the ones it names in a body field, or
     * the route's own project.
     *
     * @return list<string>
     */
    private function targets(Request $request, string $operation): array
    {
        if (! $this->actsOnProject($request, $operation)) {
            return [];
        }

        if (ProjectFields::named($operation) !== []) {
            return ProjectFields::namedIn($request, $operation);
        }

        $username = (string) $request->route('username');

        return $username === '' ? [] : [$username];
    }

    /**
     * Whether this request is the refused mode of a conditional operation. The
     * rest are refused whatever they carry.
     */
    private function actsOnProject(Request $request, string $operation): bool
    {
        return match ($operation) {
            'POST /projects/{username}/containers/action' => $this->refusesProjectAction($request),
            'POST /projects/{username}/containers/{service}/action' => in_array($request->input('action'), self::STOPPING_SERVICE_ACTIONS, true),
            'PUT /projects/{username}/env-vars' => $request->input('apply', 'recreate') !== 'none',
            'PUT /projects/{username}' => $request->filled('domain') || $request->filled(WorkloadChange::FIELD),
            'PUT /projects/{username}/settings/{key}' => Settings::normalizeKey((string) $request->route('key')) === Settings::KEY_WORKLOAD,
            self::UPDATE_DOMAIN => $this->movesTheAppAddress($request),
            'DELETE /projects/{username}/domains/{domain}' => $this->deletesMainDomain($request),
            default => true,
        };
    }

    /**
     * A project-level action is refused when it stops the app, or when `up`
     * rewrites the run file from the compose file on disk first, which starts
     * the app on whatever that now holds, stored environment included.
     */
    private function refusesProjectAction(Request $request): bool
    {
        $action = $request->input('action');
        if (in_array($action, self::STOPPING_ACTIONS, true)) {
            return true;
        }

        return $action === 'up' && $this->upRegeneratesRunFile((string) $request->route('username'));
    }

    private function upRegeneratesRunFile(string $username): bool
    {
        $runtime = User::findByUsername($username)?->project(app(System::class))->runtime();

        return $runtime instanceof Dind
            && ContainerOperations::actionRegeneratesRunFile($runtime, 'up');
    }

    /**
     * Deleting the main domain renames the project itself. Removing any other
     * domain of it is not something the setting guards.
     */
    private function deletesMainDomain(Request $request): bool
    {
        return $this->isMainDomain($request);
    }

    /**
     * Making another domain the main one, or changing the main domain's HTTPS ports, moves the address the app is
     * built for, which redeploys it. Sending back what is already there moves nothing, `main` included.
     */
    private function movesTheAppAddress(Request $request): bool
    {
        $domain = $this->ownMainDomain($request);
        if ($domain === null) {
            return $request->boolean('main');
        }

        return $this->changesPorts($request, $domain);
    }

    private function changesPorts(Request $request, Domain $domain): bool
    {
        $current = HttpsPorts::of($domain);
        $asked = $request->has(HttpsPorts::PORTS_KEY) ? (array) $request->input(HttpsPorts::PORTS_KEY) : $current;
        $askedMain = $request->has(HttpsPorts::MAIN_KEY) ? $request->input(HttpsPorts::MAIN_KEY) : HttpsPorts::main($domain);
        $sorted = static function (array $ports): array {
            $ints = array_map('intval', $ports);
            sort($ints);

            return $ints;
        };

        return $sorted($asked) !== $sorted($current) || (int) $askedMain !== HttpsPorts::main($domain);
    }

    private function isMainDomain(Request $request): bool
    {
        return $this->ownMainDomain($request) !== null;
    }

    /** The route's domain as the domain controllers look it up: a trailing dot names the same domain. */
    private function ownMainDomain(Request $request): ?Domain
    {
        $domain = Domain::findByName(rtrim(strtolower((string) $request->route('domain')), '.'));

        return $domain !== null
            && $domain->type === 'main'
            && strcasecmp((string) $domain->user?->username, (string) $request->route('username')) === 0
            ? $domain : null;
    }

    private function refuse(string $username): JsonResponse
    {
        $lift = User::findByUsername($username)?->isSystem() === true
            ? 'make it an ordinary project first, since a system project is always protected'
            : 'clear its protected setting first';

        return Refusal::json(409, 'project', self::CODE, "Project '{$username}' is protected from API and MCP tokens. Deleting, "
            ."stopping or redeploying it needs an operator to {$lift}.", $username);
    }
}
