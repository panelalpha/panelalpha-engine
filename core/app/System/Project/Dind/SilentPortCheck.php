<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Health\CheckResult;
use App\Lib\Deploy\Health\HealthCheck;
use App\Lib\Deploy\Port\ListeningSockets;
use App\Lib\Deploy\Port\SilentPort;
use App\System\Project\Dind as DindProject;
use Illuminate\Support\Facades\Log;

/**
 * Nothing answered and nothing is restarting: per container publishing a probed port, what it listens on
 * instead. {@see SilentPort}.
 */
final class SilentPortCheck
{
    public const ID = 'app-port-silent';

    public const UNPUBLISHED_ID = 'app-port-unpublished';

    private const TIMEOUT_SECONDS = 30;

    public function __construct(
        private DindProject $project,
    ) {}

    /**
     * The failed check, its evidence naming the services up but bound to nothing yet, which the deploy waits on.
     *
     * @param  list<array<string, mixed>>  $results  the probe's per-port results
     * @return array<string, mixed>|null
     */
    public function check(array $results): ?array
    {
        $silent = self::silentPorts($results);
        if ($silent === null || $silent === []) {
            return null;
        }

        try {
            $ps = $this->project->accountDaemon()->stackPs(false, self::TIMEOUT_SECONDS);
            if (SilentPort::publishers($ps, $silent) === []) {
                return self::unpublished($silent, SilentPort::publishedElsewhere($ps, $silent));
            }
            [$findings, $starting, $loopback] = $this->diagnose($ps, $silent);
        } catch (\Throwable $e) {
            Log::debug('Silent-port check could not run: '.AppHealth::trimReason($e->getMessage()));

            return null;
        }
        if ($findings === []) {
            return null;
        }

        return [
            'id' => self::ID,
            'group' => 'runtime',
            'status' => CheckResult::STATUS_FAIL,
            'severity' => HealthCheck::SEVERITY_ERROR,
            'title' => 'The application is running but does not answer on the port it publishes.',
            'detail' => implode(' ', $findings),
            'fix' => 'Its output is in the deploy log and in the container output.',
            'evidence' => [
                'silent' => $findings,
                'starting' => array_values(array_unique($starting)),
                'loopback' => array_values(array_unique($loopback)),
            ],
        ];
    }

    /**
     * The ports nobody answered on; null once one answered. One that answered a 5xx is not silent: that is an
     * application error, which the response checks report.
     *
     * @param  list<array<string, mixed>>  $results
     * @return ?list<int>
     */
    private static function silentPorts(array $results): ?array
    {
        $silent = [];
        foreach ($results as $result) {
            if (($result['status'] ?? null) === AppHealth::STATUS_OK) {
                return null;
            }
            if (($result['http_code'] ?? null) !== null) {
                continue;
            }
            $silent[] = (int) ($result['port'] ?? 0);
        }

        return $silent;
    }

    /**
     * The project is routed to a port no running container publishes, while others publish one: nothing can answer
     * there, and no check said so.
     *
     * @param  list<int>  $silent
     * @param  list<string>  $elsewhere
     * @return array<string, mixed>|null
     */
    private static function unpublished(array $silent, array $elsewhere): ?array
    {
        if ($elsewhere === []) {
            return null;
        }
        $ports = implode(', ', $silent);

        return [
            'id' => self::UNPUBLISHED_ID,
            'group' => 'runtime',
            'status' => CheckResult::STATUS_FAIL,
            'severity' => HealthCheck::SEVERITY_ERROR,
            'title' => 'No container publishes the port the project is routed to.',
            'detail' => "The project is routed to port {$ports}, which no running container publishes; the stack publishes "
                .implode(', ', $elsewhere).'.',
            'fix' => 'Publish the application on the routed port in the compose file, or redeploy so the engine detects the port it serves on.',
            'evidence' => ['routed' => $silent, 'published' => $elsewhere],
        ];
    }

    /**
     * @param  list<int>  $silent
     * @return array{0: list<string>, 1: list<string>, 2: list<string>} the findings, the services bound to nothing, and
     *                                                                  those of them already listening on loopback elsewhere
     */
    private function diagnose(string $ps, array $silent): array
    {
        $findings = [];
        $starting = [];
        $loopback = [];
        $read = [];
        foreach (SilentPort::publishers($ps, $silent) as $publisher) {
            $sockets = $read[$publisher['name']] ??= $this->socketsOf($publisher['name']);
            $findings[] = SilentPort::diagnose(
                $publisher['service'],
                $publisher['published'],
                $publisher['target'],
                $sockets,
                $publisher['php']
            );
            if (SilentPort::listensOnNothing($sockets, $publisher['target'])) {
                $starting[] = $publisher['service'];
            }
            if (SilentPort::listensOnlyOnLoopbackElsewhere($sockets, $publisher['target'])) {
                $loopback[] = $publisher['service'];
            }
        }

        return [array_values(array_unique($findings)), $starting, $loopback];
    }

    /**
     * The services a {@see check()} result found running with nothing bound.
     *
     * @param  array<string, mixed>|null  $check
     * @return list<string>
     */
    public static function starting(?array $check): array
    {
        return self::evidenceList($check, 'starting');
    }

    /**
     * The starting services already listening on loopback on another port.
     *
     * @param  array<string, mixed>|null  $check
     * @return list<string>
     */
    public static function onLoopbackElsewhere(?array $check): array
    {
        return self::evidenceList($check, 'loopback');
    }

    /**
     * @param  array<string, mixed>|null  $check
     * @return list<string>
     */
    private static function evidenceList(?array $check, string $key): array
    {
        $list = $check['evidence'][$key] ?? [];

        return is_array($check) && ($check['id'] ?? null) === self::ID && is_array($list)
            ? array_values(array_filter($list, is_string(...)))
            : [];
    }

    /**
     * What the container listens on, read from its process: the image may ship
     * neither `ss` nor a shell.
     *
     * @return list<array{addr: string, port: int}>
     */
    private function socketsOf(string $container): array
    {
        return ListeningSockets::fromProcNet(
            $this->project->accountDaemon()->listeningSockets($container, self::TIMEOUT_SECONDS)
        );
    }
}
