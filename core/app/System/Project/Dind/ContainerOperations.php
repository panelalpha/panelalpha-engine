<?php

namespace App\System\Project\Dind;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Task\LogStreamLimiter;
use App\Support\JobBudget;
use App\System\Project\Dind as DindProject;

/**
 * Container/service-level operations on the user's inner compose project.
 */
final class ContainerOperations
{
    private const COMPOSE_TIMEOUT = JobBudget::CLEANUP_SECONDS;

    /** The most lines one logs read returns; rotation keeps a container's log to ~30 MB. */
    public const MAX_LOG_LINES = 5000;

    /** How long one log follow runs before it ends itself. */
    public const FOLLOW_SECONDS = LogStreamLimiter::MAX_SECONDS;

    /** Silence after which a follow asks whether its reader is still there. */
    public const FOLLOW_IDLE_SECONDS = 2;

    /** The longest partial line a follow buffers before flushing it as its own line. */
    public const MAX_LINE_BYTES = 65536;

    /** How long a stream waits for compose to know the service; a slow answer refuses nothing. */
    public const SERVICE_CHECK_SECONDS = 10;

    /**
     * A service name as a request may give it; a leading '-' would reach compose as a flag.
     * \z, since $ also matches before a final newline.
     */
    public const SERVICE_NAME = '/^[a-zA-Z0-9_][a-zA-Z0-9_-]*\z/';

    /** Actions that start the app again. */
    private const STARTING_ACTIONS = ['up', 'start', 'restart', 'pull'];

    /** Service actions that start the app again. */
    private const STARTING_SERVICE_ACTIONS = ['start', 'restart'];

    /** Actions whose `up` builds an image the account lacks, held as a deploy's build is. */
    private const BUILDING_ACTIONS = ['up', 'pull'];

    /** Actions that create containers from the compose files, checked first since the account can rewrite them. */
    private const CREATING_ACTIONS = ['up', 'pull'];

    /** The code of an action refused because the account's own container is not running. */
    public const ACCOUNT_CONTAINER_DOWN = 'account_container_down';

    public function __construct(
        private DindProject $project,
        private ShellOperations $shell,
    ) {}

    /**
     * The stack's containers, stopped and one-off ones too, as `docker compose ps --format json --all` prints them; none
     * when the account's daemon cannot say.
     *
     * @return list<array<string, mixed>>
     */
    public function getContainers(): array
    {
        try {
            return $this->project->accountDaemon()->stackRows(true);
        } catch (\Exception) {
            return [];
        }
    }

    /**
     * Inner compose stop for backup downtime (throws on failure); whether a service was running for it to stop.
     */
    public function composeStop(): bool
    {
        $running = $this->runsAnyService();

        try {
            $this->shell->execAsUser(
                $this->project->userAppCompose()->stop(),
                [],
                self::COMPOSE_TIMEOUT,
            );
        } catch (\Throwable $e) {
            throw new \RuntimeException('compose stop failed: '.$e->getMessage(), 0, $e);
        }

        return $running;
    }

    /**
     * Inner compose start (resume, no rebuild) of what {@see composeStop()} stopped.
     */
    public function composeStart(): void
    {
        $this->shell->execAsUser(
            $this->project->userAppCompose()->start(),
            [],
            self::COMPOSE_TIMEOUT,
        );
    }

    /**
     * Brings the stack up from its compose file without building, after a restore put the files back: a service whose
     * container was removed since is made again, which `compose start` does not do.
     */
    public function composeUpWithoutBuild(): void
    {
        $this->project->environment()->refuseEscapingComposeFiles();
        $this->finishInstallBefore('up');
        $this->shell->execAsUser(
            $this->project->userAppCompose()->up(build: false),
            [],
            self::COMPOSE_TIMEOUT,
        );
    }

    /**
     * A container made from the run file of the first deploy would install again. One that stays is not touched: the
     * changed phase would recreate it, and what the app wrote inside it would go. `down` counts, as it removes the
     * container that tells whether the install finished.
     */
    private function finishInstallBefore(string $action): void
    {
        if (! $this->project->userModel()->deploysAsUpgrade()) {
            return;
        }
        if (in_array($action, ['pull', 'down'], true) || ! $this->appHasContainer()) {
            $this->project->composeWriter()->finishInstallOnceDeployed();
        }
    }

    /** A daemon that cannot say has none, as {@see finishInstallBefore()} then loses no data. */
    private function appHasContainer(): bool
    {
        try {
            return $this->project->accountDaemon()->stackContainerIds(stopped: true, service: GeneratedCompose::APP_SERVICE) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The services the compose file runs (not scaled to 0) that have no container at all; none when compose or the
     * daemon cannot say, so a start goes on as it did.
     *
     * @return list<string>
     */
    public function servicesWithoutContainer(): array
    {
        try {
            $config = json_decode($this->shell->execAsUser($this->project->userAppCompose()->config(), [], 60), true);
            $services = is_array($config) && is_array($config['services'] ?? null) ? $config['services'] : [];
            $daemon = $this->project->accountDaemon();
            $missing = [];
            foreach ($services as $name => $service) {
                $name = (string) $name;
                if (self::scaledToNone($service) || $daemon->stackContainerIds(stopped: true, service: $name) !== []) {
                    continue;
                }
                $missing[] = $name;
            }

            return $missing;
        } catch (\Throwable) {
            return [];
        }
    }

    private static function scaledToNone(mixed $service): bool
    {
        return is_array($service)
            && (($service['scale'] ?? null) === 0 || (is_array($service['deploy'] ?? null) && ($service['deploy']['replicas'] ?? null) === 0));
    }

    /** A daemon that cannot say has none: `compose start` with no container to start fails. */
    public function hasStoppedServices(): bool
    {
        try {
            $daemon = $this->project->accountDaemon();

            return array_diff($daemon->stackContainerIds(stopped: true), $daemon->stackContainerIds()) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /** A daemon that cannot say counts as running: a start that finds nothing costs less than an app left down. */
    private function runsAnyService(): bool
    {
        try {
            return $this->project->accountDaemon()->stackContainerIds() !== [];
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    public function projectAction(string $action): array
    {
        $allowed = ['up', 'start', 'stop', 'restart', 'down', 'pull'];
        if (! in_array($action, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid project action: {$action}");
        }

        try {
            if (in_array($action, self::STARTING_ACTIONS, true)) {
                (new AccountMapping($this->project))->ensureMapped();
            }
            $this->refreshRunFileBefore($action);
            if (in_array($action, self::CREATING_ACTIONS, true)) {
                $this->project->environment()->refuseEscapingComposeFiles();
            }
            if ($action === 'down' || in_array($action, self::CREATING_ACTIONS, true)) {
                $this->finishInstallBefore($action);
            }
            $stdout = $this->runAction($action);
            $this->clearStoppedByRequest($action);

            return ['stdout' => $stdout, 'stderr' => '', 'exit_code' => 0];
        } catch (\Exception $e) {
            $this->refuseWithoutAccountContainer($action);

            return ['stdout' => '', 'stderr' => $e->getMessage(), 'exit_code' => 1];
        }
    }

    /**
     * Every action runs in the account's container. A new one would lack the images the project's daemon held, which
     * only a rebuild makes again, so the action is refused with that way out instead of Docker's own error.
     *
     * @throws ProblemException 409
     */
    private function refuseWithoutAccountContainer(string $action): void
    {
        try {
            $running = $this->project->isRunning();
        } catch (\Throwable) {
            return;
        }
        if ($running) {
            return;
        }

        throw ProblemException::conflict(
            'action',
            self::ACCOUNT_CONTAINER_DOWN,
            "The project's container is not running, so `{$action}` cannot run in it: rebuild the project to create it again.",
        );
    }

    private function runAction(string $action): string
    {
        $run = fn (): string => $action === 'pull' ? $this->pullAndUp() : $this->runProjectAction($action);

        return in_array($action, self::BUILDING_ACTIONS, true)
            ? $this->project->innerBuildGuard()->during($run)
            : $run();
    }

    private function pullAndUp(): string
    {
        $pullOut = $this->shell->execAsUser($this->project->userAppCompose()->pull(), [], 600);
        $this->project->environment()->refuseEscapingComposeFiles();
        $upOut = $this->shell->execAsUser(
            $this->project->userAppCompose()->up(removeOrphans: true),
            [],
            600
        );

        return $pullOut."\n".$upOut;
    }

    private function runProjectAction(string $action): string
    {
        $cmd = $this->projectActionCommand($action);

        $stdout = $this->shell->execAsUser($cmd, [], 600);
        $this->cleanUpAfter($action);

        return $stdout;
    }

    /** @return list<string> */
    private function projectActionCommand(string $action): array
    {
        $compose = $this->project->userAppCompose();

        return match ($action) {
            'up' => $compose->up(removeOrphans: true),
            'start' => $compose->start(),
            'stop' => $compose->stop(),
            'restart' => $compose->restart(),
            'down' => $compose->down(),
            default => throw new \InvalidArgumentException("Invalid project action: {$action}"),
        };
    }

    /** @return list<string> */
    private function serviceActionCommand(string $action, string $service): array
    {
        $compose = $this->project->userAppCompose();

        return match ($action) {
            'start' => $compose->start($service),
            'stop' => $compose->stop($service),
            'restart' => $compose->restart($service),
            default => throw new \InvalidArgumentException("Invalid service action: {$action}"),
        };
    }

    /**
     * `down` leaves the anonymous volumes of VOLUME images behind, so those go after it; named ones are app data.
     * A failed cleanup leaves the disk for the next `down` to reclaim; the action itself worked.
     */
    private function cleanUpAfter(string $action): void
    {
        if ($action !== 'down') {
            return;
        }
        try {
            $this->project->accountDaemon()->pruneAnonymousVolumes(120);
        } catch (\Exception) {
        }
    }

    /**
     * Whether `$action` must regenerate the hardened run file from the client's compose file first:
     * only where the run file derives from it (compose strategies, or a welcome account with one).
     */
    public static function regeneratesRunFile(
        string $action,
        ?string $strategy,
        bool $hasGitRepo,
        bool $hasClientCompose,
    ): bool {
        if ($action !== 'up' && $action !== 'pull') {
            return false;
        }
        if ($strategy === Strategies::COMPOSE || $strategy === Strategies::PAEMD) {
            return true;
        }

        return $strategy === null && ! $hasGitRepo && $hasClientCompose;
    }

    /**
     * Whether `$action` on this project rewrites the run file from the compose
     * file on disk before running it, so it starts on whatever that now holds.
     */
    public static function actionRegeneratesRunFile(DindProject $project, string $action): bool
    {
        $user = $project->userModel();

        return self::regeneratesRunFile(
            $action,
            $user->getDeployStrategy(),
            $user->getGitRepo() !== null,
            $project->userAppExistingComposeFilePath() !== null,
        );
    }

    /** Whether the project is still the welcome site: no strategy, no repository and no compose file of its own. */
    private static function isWelcomeAccount(DindProject $project): bool
    {
        $user = $project->userModel();

        return $user->getDeployStrategy() === null
            && $user->getGitRepo() === null
            && $project->userAppExistingComposeFilePath() === null;
    }

    /** Writes the run file again where an `up` would, so it is checked as the `up` will find it. */
    public function refreshRunFile(): void
    {
        $this->refreshRunFileBefore('up');
    }

    /**
     * Rewrites the run file only; no clone, no image build, no prepare.
     */
    private function refreshRunFileBefore(string $action): void
    {
        if (! self::actionRegeneratesRunFile($this->project, $action)) {
            $this->refreshWelcomeRunFile();

            return;
        }

        $this->project->strategy()->refreshComposeRunFile(
            $this->project->userAppDirPath(),
            $this->project->userModel()->getChownString(),
        );
    }

    /** Best effort: a run file left as it was fails in compose with compose's own error. */
    private function refreshWelcomeRunFile(): void
    {
        try {
            if (self::isWelcomeAccount($this->project)) {
                (new WelcomeBootstrap($this->project, new Paths($this->project)))->refreshRunFile();
            }
        } catch (\Throwable) {
        }
    }

    /**
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    public function serviceAction(string $service, string $action): array
    {
        $allowed = ['start', 'stop', 'restart'];
        if (! in_array($action, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid service action: {$action}");
        }
        self::assertServiceName($service);

        try {
            if (in_array($action, self::STARTING_SERVICE_ACTIONS, true)) {
                (new AccountMapping($this->project))->ensureMapped();
            }
            $this->refreshWelcomeRunFile();
            $output = $this->shell->execAsUser(
                $this->serviceActionCommand($action, $service),
                [],
                120
            );
            $this->clearStoppedByRequest($action);

            return ['stdout' => $output, 'stderr' => '', 'exit_code' => 0];
        } catch (\Exception $e) {
            $this->refuseWithoutAccountContainer($action);
            $this->refuseUnknownService($service, $e->getMessage());

            return ['stdout' => '', 'stderr' => $e->getMessage(), 'exit_code' => 1];
        }
    }

    /**
     * Whatever starts the app again ends a stop that was asked for. A failure only loses
     * health-sweep bookkeeping; the action itself worked.
     */
    private function clearStoppedByRequest(string $action): void
    {
        if (! in_array($action, self::STARTING_ACTIONS, true)) {
            return;
        }
        try {
            $this->project->userModel()->markAppStoppedByRequest(false);
        } catch (\Throwable) {
        }
    }

    public function getServiceLogs(string $service, int $lines = 200, ?string $since = null, ?string $until = null): string
    {
        return $this->readServiceLogs($service, $lines, $since, $until, 60);
    }

    /**
     * Refuses a service the project does not have. Compose decides, as the
     * follow would: it takes a profiled service that `config --services` leaves out.
     */
    public function assertServiceExists(string $service): void
    {
        $this->readServiceLogs($service, 0, null, null, self::SERVICE_CHECK_SECONDS);
    }

    private function readServiceLogs(string $service, int $lines, ?string $since, ?string $until, int $timeout): string
    {
        self::assertServiceName($service);

        try {
            return $this->shell->execAsUser(
                $this->project->userAppCompose()->logs($service, $lines, false, $since, $until),
                [],
                $timeout
            );
        } catch (\Exception $e) {
            $this->refuseUnknownService($service, $e->getMessage());

            return $e->getMessage();
        }
    }

    /**
     * Whether compose refused this very name, quoted or not; not a longer name,
     * a dependency, or a profiled service it calls disabled.
     */
    private static function meansNoSuchService(string $error, string $service): bool
    {
        $name = preg_quote($service, '/');

        return preg_match('/no such service: "?'.$name.'(?![\w.-])(?!"?: disabled)/', $error) === 1;
    }

    /** Throws service_not_found when compose refused the service and does not list it either. */
    private function refuseUnknownService(string $service, string $error): void
    {
        if (! self::meansNoSuchService($error, $service)) {
            return;
        }

        $services = $this->listedServices();
        $listedAfterAll = in_array($service, $services, true);
        if ($listedAfterAll) {
            return;
        }

        throw self::serviceNotFound($service, $services);
    }

    /**
     * Every profile's services (logs and actions take a profiled one too), sorted because compose
     * orders them differently per call; empty when compose cannot list them.
     *
     * @return list<string>
     */
    private function listedServices(): array
    {
        try {
            $listed = $this->shell->execAsUser(
                $this->project->userAppCompose()->services(),
                [],
                60
            );
        } catch (\Exception) {
            return [];
        }
        $names = array_map('trim', explode("\n", $listed));
        $services = array_values(array_filter($names, static fn (string $s): bool => $s !== ''));
        sort($services, SORT_NATURAL);

        return $services;
    }

    /**
     * `expected` names every service; the message shows ten (as a missing git branch does)
     * and `examples` five (as the `in` rule does).
     *
     * @param  list<string>  $services
     */
    private static function serviceNotFound(string $service, array $services): ProblemException
    {
        $message = "The project has no service named '{$service}'.";
        if ($services === []) {
            return ProblemException::one('service', 'service_not_found', $message);
        }

        $more = count($services) - 10;
        $message .= ' Its services: '.implode(', ', array_slice($services, 0, 10))
            .($more > 0 ? " and {$more} more" : '').'.';

        return ProblemException::one('service', 'service_not_found', $message, [
            'expected' => 'one of: '.implode(', ', $services),
            'examples' => array_slice($services, 0, 5),
        ]);
    }

    /**
     * Follow a service's log for FOLLOW_SECONDS, handing each line and its timestamp to $onLine;
     * $onIdle runs after every FOLLOW_IDLE_SECONDS without a line.
     *
     * @param  callable(string, ?string): void  $onLine
     * @param  ?callable(): void  $onIdle
     */
    public function followServiceLogs(string $service, int $lines, ?string $since, callable $onLine, ?callable $onIdle = null): void
    {
        self::assertServiceName($service);

        $buffer = '';
        $this->shell->followAsUser(
            $this->project->userAppCompose()->logs($service, $lines, true, $since),
            self::FOLLOW_SECONDS,
            function (string $type, string $data) use (&$buffer, $onLine): void {
                $buffer = self::emitBufferedLines($buffer.$data, $onLine);
            },
            $onIdle,
            self::FOLLOW_IDLE_SECONDS,
        );
        if ($buffer !== '') {
            $onLine(...self::splitTimestamp(rtrim(substr($buffer, 0, self::MAX_LINE_BYTES), "\r")));
        }
    }

    /**
     * Hand every complete line to $onLine, and a partial one once it reaches MAX_LINE_BYTES so output
     * without newlines cannot grow the worker's memory; returns what is left over.
     *
     * @param  callable(string, ?string): void  $onLine
     */
    private static function emitBufferedLines(string $buffer, callable $onLine): string
    {
        while (($end = strpos($buffer, "\n")) !== false) {
            $raw = rtrim(substr($buffer, 0, $end), "\r");
            $buffer = (string) substr($buffer, $end + 1);
            $onLine(...self::splitTimestamp($raw));
        }
        while (strlen($buffer) >= self::MAX_LINE_BYTES) {
            $onLine(...self::splitTimestamp(substr($buffer, 0, self::MAX_LINE_BYTES)));
            $buffer = (string) substr($buffer, self::MAX_LINE_BYTES);
        }

        return $buffer;
    }

    /**
     * `--timestamps` puts docker's RFC 3339 time first on every line.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function splitTimestamp(string $raw): array
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2}T\S+) (.*)$/s', $raw, $m) === 1) {
            return [$m[2], $m[1]];
        }

        return [$raw, null];
    }

    private static function assertServiceName(string $service): void
    {
        if (! preg_match(self::SERVICE_NAME, $service)) {
            throw new \InvalidArgumentException("Invalid service name: {$service}");
        }
    }
}
