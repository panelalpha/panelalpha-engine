<?php

namespace App\Http\Middleware;

use App\Auth\ApiSurface;
use App\Auth\ProjectFields;
use App\Auth\RequestToken;
use App\Http\Responses\Refusal;
use App\Lib\Findings\Hints\Hints;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A suspended project takes no writes from a token: its files, databases, cron
 * jobs, FTP and SFTP accounts, domains, deploys and WordPress stay as they were
 * until it is unsuspended. Suspending only switched its sites to the suspended
 * page, so a REST or MCP call kept changing a project its owner had stopped.
 *
 * Reads pass, and so do the operator's own actions on the account: suspend,
 * unsuspend, turning its file logins off or on, delete, its limits and
 * settings, a backup, template, clone or staging copy of it (a template is
 * usually kept suspended), cancelling its deploy, stopping its containers and
 * ending its SFTP sessions. A push is refused when the project it lands on is
 * suspended.
 * The operator's own `pae` commands carry no token and are not affected.
 */
class EnsureProjectNotSuspended
{
    /** The stable code a refusal carries, beside the message. */
    public const CODE = 'project_suspended';

    private const MUTATING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const PUSH = 'POST /projects/{username}/push';

    /**
     * Mutating operations a suspended project still takes, by the key
     * ApiSurface::keyFor() produces.
     *
     * @var list<string>
     */
    private const ALLOWED = [
        'PUT /projects/{username}/suspend',
        'PUT /projects/{username}/unsuspend',
        'PUT /projects/{username}/file-logins/disable',
        'PUT /projects/{username}/file-logins/enable',
        'DELETE /projects/{username}',
        'PUT /projects/{username}',
        'PUT /projects/{username}/settings/{key}',
        'DELETE /projects/{username}/settings/{key}',
        'POST /projects/{username}/backups',
        'DELETE /projects/{username}/backups/{id}',
        'PUT /projects/{username}/backup-schedule',
        'DELETE /projects/{username}/backup-schedule',
        'POST /projects/{username}/templates',
        'POST /projects/{username}/clone',
        'POST /projects/{username}/staging',
        'POST /projects/{username}/backups/{id}/restore-into',
        'POST /projects/{username}/deploy-cancel',
        'POST /projects/{username}/sftp-accounts/kill-sessions',
        'POST /projects/{username}/sftp-accounts/{sftpUser}/kill-sessions',
    ];

    /** Container actions that only stop the account's workload. */
    private const STOPPING_ACTIONS = ['stop', 'down'];

    public function handle(Request $request, Closure $next): mixed
    {
        if (RequestToken::of($request) === null || ! in_array(strtoupper($request->method()), self::MUTATING, true)) {
            return $next($request);
        }

        $operation = ApiSurface::keyFor($request->route(), $request->method());
        if ($operation === null || ! str_contains($operation, Hints::PROJECT_ROUTE) || $this->allowed($request, $operation)) {
            return $next($request);
        }

        foreach ($this->targets($request, $operation) as $username) {
            if (User::findByUsername($username)?->status === 'suspended') {
                return $this->refuse($username);
            }
        }

        return $next($request);
    }

    /**
     * The route's project, and the project a push lands on.
     *
     * @return list<string>
     */
    private function targets(Request $request, string $operation): array
    {
        $names = [(string) $request->route('username')];
        if ($operation === self::PUSH) {
            $names = [...$names, ...ProjectFields::namedIn($request, $operation)];
        }

        return array_values(array_filter($names, static fn (string $name): bool => $name !== ''));
    }

    private function allowed(Request $request, string $operation): bool
    {
        if (in_array($operation, self::ALLOWED, true)) {
            return true;
        }

        return match ($operation) {
            'POST /projects/{username}/containers/action',
            'POST /projects/{username}/containers/{service}/action' => in_array($request->input('action'), self::STOPPING_ACTIONS, true),
            default => false,
        };
    }

    private function refuse(string $username): JsonResponse
    {
        return Refusal::json(409, 'project', self::CODE, "Project '{$username}' is suspended: its files, databases, cron jobs, "
            .'accounts, domains and deploys cannot be changed until it is unsuspended.', $username);
    }
}
