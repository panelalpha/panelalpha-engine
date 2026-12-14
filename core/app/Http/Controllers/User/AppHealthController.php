<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\System\Project\Dind;
use App\System\Project\Dind\AppHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * Is the deployed application answering?
 *
 * Thin wrapper over {@see AppHealth} —
 * the same probe the deploy pipeline runs at the end of every deploy, exposed
 * so the panel can show app status without tailing a deploy log.
 */
class AppHealthController extends Controller
{
    /** Checks running at once across every caller: each holds a PHP-FPM worker of the pool the REST API and MCP share. */
    public const CONCURRENT_CHECKS = 4;

    /** The most one check's attempts wait on the app's answer, timeout times attempts. */
    public const PROBE_SECONDS = 30;

    /** The ceiling of the port probe, whatever number of ports the app publishes. */
    public const CEILING_SECONDS = 90;

    /** A check's slot outlives any check; one a dead worker held frees itself after this. */
    public const SLOT_SECONDS = 300;

    /** The attempts kept from those asked, so that timeout times attempts stays within {@see PROBE_SECONDS}. */
    public static function attemptsWithin(int $timeout, int $attempts): int
    {
        return max(1, min($attempts, intdiv(self::PROBE_SECONDS, max(1, $timeout))));
    }

    private function getDind(string $username): Dind
    {
        $user = $this->projectOr404($username);
        if ($user->getTemplate() !== 'dind') {
            $this->refuseNonContainerProject();
        }

        $runtime = $user->project()->runtime();
        if (! $runtime instanceof Dind) {
            $this->refuseNonContainerProject();
        }

        return $runtime;
    }

    private function refuseNonContainerProject(): never
    {
        abort(new JsonResponse(['message' => 'App health checks work only on container projects (template dind).'], 403));
    }

    #[OA\Get(
        path: '/projects/{username}/app/health',
        summary: 'Check that the deployed application answers on its published ports',
        description: 'Probes each port the application publishes from inside the account container, over loopback. '
            .'Does not go through the domain, DNS, TLS or the reverse proxy, so a failure here means the application '
            .'itself is not answering. `healthy` is false when a published port does not answer, or when only the '
            .'engine\'s own placeholder page answers (a project the engine could not recognise, 404 on every path), '
            .'and null when the application publishes no port to probe. `checks` answers a different question: not '
            .'whether something answered, but whether what answered is the application - a static site that has lost '
            .'its front page answers 404 on `/` while every other page works. Each check names a stable id, the group it came from, and where it can be said, '
            .'what to do about it. `serving` is the one-word summary: `ok`, or what is being served instead. '
            .'A `secrets-readable` warning names stored secrets that cannot be decoded. '
            .'Fewer attempts run than asked when `timeout` times `attempts` exceeds 30 seconds, and at most 4 checks run '
            .'at once across every caller.',
        x: ['mcp-description' => 'Probes the app on its published ports from inside its container, bypassing domain, '
            .'DNS, TLS and proxy. `healthy`: the app answered (false for the engine\'s placeholder page; null: no port published). `serving`: whether it '
            .'is the app - `ok`, or what answered instead; `checks` say why and what to do. It returns that status '
            .'and, on an error page, its title - never the page\'s content; read the page itself with `ssh_run`.'],
        security: [['bearerAuth' => []]],
        tags: ['Containers'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'timeout', in: 'query', required: false, schema: new OA\Schema(maximum: 30, type: 'integer', default: 5)),
            new OA\Parameter(name: 'attempts', in: 'query', required: false, schema: new OA\Schema(maximum: 10, type: 'integer', default: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Health report', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', properties: [
                        new OA\Property(property: 'healthy', type: 'boolean', nullable: true),
                        new OA\Property(
                            property: 'serving',
                            type: 'string',
                            description: '`ok` when the application is serving itself; otherwise what it is serving '
                                .'instead - `placeholder`, `missing_entry`, `directory_listing`, `error_page` - or '
                                .'`unknown` when nothing answered. `restarting` means nothing answered because the '
                                .'container keeps exiting, which is a different problem from `unknown`: the process '
                                .'is never up rather than up and not publishing. `unclaimed_install` means `/` redirects to the '
                                .'application\'s own unfinished installer, which the first visitor can complete; it is a warning '
                                .'and does not make the deploy partial.'
                        ),
                        new OA\Property(property: 'ports', type: 'array', items: new OA\Items(properties: [
                            new OA\Property(property: 'port', type: 'integer'),
                            new OA\Property(property: 'scheme', type: 'string', nullable: true),
                            new OA\Property(property: 'status', type: 'string', enum: ['ok', 'fail']),
                            new OA\Property(property: 'http_code', type: 'integer', nullable: true),
                            new OA\Property(property: 'time', type: 'number', nullable: true),
                            new OA\Property(property: 'detail', type: 'string'),
                        ], type: 'object')),
                        new OA\Property(property: 'checks', type: 'array', items: new OA\Items(properties: [
                            new OA\Property(property: 'id', type: 'string', description: 'Stable check id, e.g. `entry-served`.'),
                            new OA\Property(property: 'group', type: 'string', description: '`_baseline`, or the runtime the check belongs to.'),
                            new OA\Property(property: 'status', type: 'string', enum: ['pass', 'fail', 'skipped']),
                            new OA\Property(property: 'severity', type: 'string', enum: ['error', 'warning', 'info']),
                            new OA\Property(property: 'title', type: 'string', nullable: true, description: 'What is wrong, in one sentence; null on a check that passed, or that its own guard skipped.'),
                            new OA\Property(property: 'detail', type: 'string', nullable: true, description: 'Why, read from the project, on a failure; on a check the manifest skips, its stated reason.'),
                            new OA\Property(property: 'fix', type: 'string', nullable: true),
                            new OA\Property(property: 'evidence', type: 'object', nullable: true),
                        ], type: 'object')),
                    ], type: 'object'),
                ],
            )),
            new OA\Response(response: 429, description: 'As many checks as the engine runs at once are already running; try again after Retry-After', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $username, Request $request): JsonResponse
    {
        /**
         * @var array{
         *   timeout?: int,
         *   attempts?: int,
         * }
         */
        $params = $request->validate([
            'timeout' => 'nullable|integer|min:1|max:30',
            'attempts' => 'nullable|integer|min:1|max:10',
        ]);

        $dind = $this->getDind($username);
        $timeout = (int) ($params['timeout'] ?? 5);
        $report = $dind->appHealth()->check(
            $timeout,
            self::attemptsWithin($timeout, (int) ($params['attempts'] ?? 3)),
            ceiling: self::CEILING_SECONDS,
        );
        $secrets = AppHealth::unreadableSecretsCheck($dind->userModel());
        if ($secrets !== null) {
            $report['checks'] = [...($report['checks'] ?? []), $secrets];
        }

        return new JsonResponse(['data' => $report]);
    }
}
