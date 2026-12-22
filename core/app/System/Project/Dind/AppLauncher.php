<?php

namespace App\System\Project\Dind;

use App\Exceptions\DeployCancelledException;
use App\Lib\Deploy\CacheManager\ImageTransfer;
use App\Lib\Deploy\Compose\ComposeImageRefs;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Compose\MissingBindFiles;
use App\Lib\Deploy\Compose\ServiceHardener;
use App\Lib\Deploy\DeployLog\ComposeLogLayout;
use App\Lib\Deploy\DeployLog\DependencyFailure;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\FailureOutput;
use App\Lib\Deploy\Detect\DeployRefusal;
use App\Lib\Deploy\DetectAppPort;
use App\Lib\Deploy\Dind\DindBuildStorage;
use App\Lib\Deploy\Health\CheckResult;
use App\Lib\Deploy\Health\CliUsage;
use App\Lib\Deploy\Health\LibraryExit;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Deploy\Port\ComposePortOverlap;
use App\Lib\Deploy\Port\ComposePortScan;
use App\Lib\Deploy\Telemetry\Telemetry;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Project\Image\ImageSource;
use App\Models\User;
use App\System\Privileged\RootAccountCompose;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Generation\CheckoutAside;
use App\System\Project\Dind\Generation\RoutingSnapshot;
use App\System\Project\Dind\Generation\ZeroDowntimeRedeploy;
use App\System\Project\Dind\Inner\ImageSeeding;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Inner `docker compose up` for clone/push and other App\System callers.
 */
final class AppLauncher
{
    private const COMPOSE_TIMEOUT_SECONDS = 3600;

    private const FAILURE_LOG_LINES = 60;

    private const FAILURE_LOG_TIMEOUT_SECONDS = 30;

    private const PS_TIMEOUT_SECONDS = 30;

    /** A gate that waits or retries before its verdict (Manticore's credential loop, SOGo's 249 s probe) is still running when `up -d` returns. */
    private const ONE_SHOT_WAIT_SECONDS = 180;

    private const ONE_SHOT_POLL_SECONDS = 2;

    /** Compose reading the run file alone ({@see refuseUnreadableComposeFile()}) needs no image and no build. */
    private const VALIDATE_TIMEOUT_SECONDS = 60;

    /**
     * Set on start()'s result when the Procfile release failed: nothing of the
     * new version was started, so whatever was running before is left as it was.
     */
    public const RELEASE_FAILED = 'release_failed';

    /** Set with RELEASE_FAILED: whether any app container was running before the release (null: unknown). */
    public const RAN_BEFORE_RELEASE = 'ran_before_release';

    /**
     * Follows `Port <n>` in the sentence {@see portConflictCause()} writes; the explainer's `port-held-in-account` rule
     * reads it back, so telemetry reports the failure as explained.
     */
    public const PORT_HELD_IN_ACCOUNT = 'is already allocated inside the account';

    /** A swap that gave up beside the running version for a volume both copies write to: it gates the in-place start. */
    private ?ZeroDowntimeRedeploy $inPlaceFor = null;

    /** Whether this start replaced the running version in place rather than behind a second copy. */
    private bool $upInPlace = false;

    /** Explainer rules for a download that failed during the build and usually succeeds on the next try. */
    private const FLAKY_DOWNLOAD_RULES = ['google-fonts-download-failed'];

    public function __construct(
        private DindProject $project,
    ) {}

    /**
     * Refuses a compose file that requires a value the engine will not invent (a client ID, a domain, a commit)
     * before any pull or build: `config --quiet` reads the run file alone, so the deploy fails in seconds instead
     * of minutes. Other parse failures are left to `up`.
     */
    private function refuseUnreadableComposeFile(): void
    {
        try {
            $this->project->shell()->execAsUserQuiet(
                $this->project->userAppCompose()->validate(),
                [],
                self::VALIDATE_TIMEOUT_SECONDS
            );
        } catch (\Throwable $e) {
            if (! DeployFailureExplainer::missesRequiredComposeVariable($e->getMessage())) {
                return;
            }

            // The refusal itself, so the one rule that names these failures explains it here too.
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * A copy an earlier redeploy left still serves when a start fails: nothing is torn down under it.
     * $forceRecreate when what the containers mount was put back under them, as a failed push does.
     *
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     *
     * @throws \Exception
     */
    public function start(bool $forceRecreate = false): array
    {
        return ZeroDowntimeRedeploy::withHeldCopy(
            $this->project->username(),
            $this->project->registryLogin()->during(fn (): array => $this->startWithLogins($forceRecreate))
        );
    }

    /**
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     *
     * @throws \Exception
     */
    private function startWithLogins(bool $forceRecreate): array
    {
        $this->inPlaceFor = null;
        $this->upInPlace = false;
        $model = $this->project->userModel();
        $strategy = $model->getDeployStrategy();
        $runtime = $model->getDeployRuntime();
        $skipBuild = DeployCompose::skipBuild($strategy, $runtime);

        if ($strategy === Strategies::COMPOSE || $strategy === Strategies::PAEMD) {
            $this->refuseUnusableImages();
        }

        $this->refuseUnreadableComposeFile();
        $this->project->environment()->refuseEscapingComposeFiles();
        $this->project->composeWriter()->finishInstallOnceDeployed();
        $this->preloadImages($strategy, $runtime, $skipBuild, $model->getDeployImage());
        if ($strategy === Strategies::COMPOSE || $strategy === Strategies::PAEMD) {
            (new BindSourceDirectories($this->project))->create();
            (new BindSourceExamples($this->project))->create();
            $this->refuseMissingBindFiles();
            $this->refuseHostPortPublishedTwice();
        }
        (new SecretSourceFileWriter($this->project))->create();
        (new BindSourceOwners($this->project))->apply();

        $pulled = $this->pullImages();
        if ($pulled !== null) {
            return $pulled;
        }
        if (! $skipBuild && $this->pullPublishedBuilds()) {
            $skipBuild = true;
        }

        $reloadAfterReclaim = fn () => $this->preloadImages($strategy, $runtime, $skipBuild, $model->getDeployImage(), afterReclaim: true);

        $build = fn (): Process|array => $this->releaseThenBringUp($skipBuild, $forceRecreate, $strategy, $runtime, $reloadAfterReclaim);
        $up = $skipBuild ? $build() : $this->project->innerBuildGuard()->during($build);

        return $this->previousIfFailedInPlace(is_array($up) ? $up : $this->outcome($up));
    }

    /**
     * @param  array{stdout: string, stderr: string, exit_code: ?int}  $result
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     */
    private function previousIfFailedInPlace(array $result): array
    {
        $swap = $this->inPlaceFor;
        if ($swap === null || ZeroDowntimeRedeploy::keptServing($result) !== null) {
            return $result;
        }
        if ($result['exit_code'] !== 0) {
            return ZeroDowntimeRedeploy::startPreviousAgain($this->project, $result);
        }
        $failure = $swap->inPlaceFailure();
        if ($failure === null) {
            return $result;
        }
        $restored = ZeroDowntimeRedeploy::startPreviousAgain($this->project, [
            'stdout' => $result['stdout'],
            'stderr' => "The new version did not become healthy once it replaced the running one in place: {$failure}. "
                .'The previous version was started again and serves.',
            'exit_code' => 1,
        ]);

        // Nothing kept to start again: the in-place start stands as any in-place start does, with its warnings.
        return ZeroDowntimeRedeploy::keptServing($restored) !== null ? $restored : $result;
    }

    /**
     * Refuses, before the build, a file the compose file binds and the checkout lacks: Compose would create an empty
     * directory in its place and Docker would then refuse the mount with an error that does not name the file.
     *
     * @see MissingBindFiles
     *
     * @throws DeployRefusal
     */
    private function refuseMissingBindFiles(): void
    {
        $missing = $this->missingBindFiles();
        if ($missing === []) {
            return;
        }
        $sentences = array_map(
            static fn (array $bind): string => MissingBindFiles::sentence($bind['source'], $bind['target']),
            $missing
        );
        throw new DeployRefusal(
            'bind-file-missing',
            implode("\n", $sentences),
            ['sources' => array_column($missing, 'source')]
        );
    }

    /**
     * Refuses two services, or the copies of one, publishing one host port before anything starts: Docker would
     * start the first, refuse the second and leave half the stack running.
     *
     * @see ComposePortOverlap
     *
     * @throws DeployRefusal
     */
    private function refuseHostPortPublishedTwice(): void
    {
        try {
            $compose = ComposeYaml::parse((string) $this->project->system()->filesystem()->fileGetContents($this->project->userAppComposeFileToRun()));
        } catch (\Throwable) {
            return;
        }
        $overlap = is_array($compose) ? ComposePortOverlap::first($compose) : null;
        if ($overlap === null) {
            return;
        }
        [$first, $second] = $overlap['services'];
        $copies = $overlap['copies'] ?? 1;
        throw new DeployRefusal(
            'compose-port-published-twice',
            ComposePortOverlap::sentence($overlap['port'], $first, $second, $copies),
            ['port' => $overlap['port'], 'protocol' => $overlap['protocol'], 'services' => $overlap['services']]
                + ($copies > 1 ? ['copies' => $copies] : [])
        );
    }

    /** @return list<array{source: string, target: string}> */
    private function missingBindFiles(): array
    {
        $fs = $this->project->system()->filesystem();
        try {
            $compose = ComposeYaml::parse((string) $fs->fileGetContents($this->project->userAppComposeFileToRun()));
        } catch (\Throwable) {
            return [];
        }

        return is_array($compose)
            // pathExists, not fileExists: a bind source the checkout has as a directory (`./data/nginx` onto
            // `/etc/nginx/conf.d`) is not missing, and refusing it would stop a project that deploys.
            ? MissingBindFiles::of($compose, $this->project->userAppDirPath(), static fn (string $path): bool => $fs->pathExists($path))
            : [];
    }

    /**
     * An `image:` docker cannot parse (`app:$TAG` with TAG unset, a placeholder digest) would reach `compose up` and
     * come back as the daemon's "invalid reference format", which names neither the service nor the variable: said
     * here, before a build, with both.
     *
     * @throws \Exception
     */
    private function refuseUnusableImages(): void
    {
        $unusable = $this->project->innerDocker()->unusableComposeImages($this->project->userAppComposeFileToRun());
        if ($unusable === []) {
            return;
        }

        throw new \Exception(ComposeImageRefs::message($unusable));
    }

    /**
     * Everything that builds: the Procfile release's image, then `up` and the swap's own build.
     *
     * @param  \Closure(): void  $reload  puts back the images the ENOSPC reclaim deletes
     * @return Process|array{stdout: string, stderr: string, exit_code: ?int} an array ends the start as it is
     */
    private function releaseThenBringUp(bool $skipBuild, bool $forceRecreate, ?string $strategy, ?string $runtime, \Closure $reload): Process|array
    {
        return $this->runRelease($skipBuild, $reload)
            ?? $this->bringUp($skipBuild, $forceRecreate || $this->mustForceRecreate($strategy, $runtime), $reload);
    }

    /** A checkout moved aside is still what the running containers read: they are recreated onto the new one, as a stop before the wipe did. */
    private function mustForceRecreate(?string $strategy, ?string $runtime): bool
    {
        return DeployCompose::forceRecreate($strategy, $runtime)
            || CheckoutAside::bindsMovedAside($this->project->username());
    }

    /**
     * `up` beside the running version when a swap is planned, in place otherwise.
     *
     * @param  \Closure(): void  $reload  puts back the images the ENOSPC reclaim deletes
     * @return Process|array{stdout: string, stderr: string, exit_code: ?int} an array ends the start as it is
     */
    private function bringUp(bool $skipBuild, bool $forceRecreate, \Closure $reload): Process|array
    {
        $swap = $this->beginPlannedSwap($skipBuild, $reload);
        if (is_array($swap)) {
            return $swap;
        }
        if ($swap === null) {
            return $this->upInPlace($skipBuild, $forceRecreate, $reload);
        }

        return $this->replaceAndFinish($swap, $forceRecreate);
    }

    /**
     * The planned swap once its build is done; null when there is none or the redeploy goes in place.
     *
     * @return ZeroDowntimeRedeploy|array{stdout: string, stderr: string, exit_code: int, previous_kept: true}|null
     */
    private function beginPlannedSwap(bool $skipBuild, \Closure $reload): ZeroDowntimeRedeploy|array|null
    {
        $swap = ZeroDowntimeRedeploy::plan($this->project);
        if ($swap === null) {
            return null;
        }
        try {
            $begun = $this->beginSwap($swap, $skipBuild, $reload);
        } catch (\Throwable $e) {
            $swap->abandon();
            throw $e;
        }
        if (is_array($begun)) {
            return $begun;
        }
        if ($begun === ZeroDowntimeRedeploy::IN_PLACE) {
            $this->inPlaceFor = $swap->previousOnFailure() ? $swap : null;

            return null;
        }

        return $swap;
    }

    /**
     * When the replaced app never answered, the previous version or the copy serves instead and that result is returned.
     *
     * @return Process|array{stdout: string, stderr: string, exit_code: ?int}
     */
    private function replaceAndFinish(ZeroDowntimeRedeploy $swap, bool $forceRecreate): Process|array
    {
        try {
            $process = $this->replaceBehind($swap, $forceRecreate);
            $rolledBack = $swap->finish($process->getExitCode() === 0, self::failureOutput($process));
        } catch (\Throwable $e) {
            $swap->abandon();
            throw $e;
        }

        return $rolledBack ?? $process;
    }

    private function upInPlace(bool $skipBuild, bool $forceRecreate, \Closure $reload): Process
    {
        $this->upInPlace = true;
        $command = $this->composeWithLogins()->up(removeOrphans: true, forceRecreate: $forceRecreate, build: ! $skipBuild);
        $announce = 'Starting application (docker compose up -d)';

        return $this->retryOnceIfPortTaken(
            $this->retryOnce($this->run($command, $announce), $command, $reload),
            $command,
            $announce
        );
    }

    /**
     * On success the site follows the new version to its port, then gates and health are checked.
     *
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     */
    private function outcome(Process $process): array
    {
        $switchedFrom = $this->switchedFrom();
        if ($process->getExitCode() !== 0) {
            return $this->upInPlace && $switchedFrom === null && $this->inPlaceFor === null
                ? $this->previousAfterFailedUp($this->failedUp($process))
                : $this->undoneSwitch($switchedFrom, $this->failedUp($process));
        }
        (new RoutingSnapshot($this->project))->apply();

        $failure = $this->gateFailure();
        if ($failure !== null) {
            $this->recordContainerOutput();

            return $this->undoneSwitch($switchedFrom, [
                'stdout' => $process->getOutput(),
                'stderr' => $failure,
                'exit_code' => 1,
            ]);
        }
        if (Workload::isWorker($this->project->userModel())) {
            return $this->settledWorker($process);
        }
        $this->settleMarkedWorkers();
        $report = $this->recordServingVerdict();
        if ($switchedFrom !== null && ($report['healthy'] ?? null) === false) {
            return $this->undoneSwitch($switchedFrom, [
                'stdout' => $process->getOutput(),
                'stderr' => 'The new version, run as a web project, is not serving: '.self::notServing((array) $report),
                'exit_code' => 1,
            ]);
        }

        return self::result($process);
    }

    /** @param  array<string, mixed>  $report */
    private static function notServing(array $report): string
    {
        $said = [];
        foreach ((array) ($report['checks'] ?? []) as $check) {
            if (is_array($check) && ($check['status'] ?? null) === CheckResult::STATUS_FAIL) {
                $said[] = trim(($check['title'] ?? '').' '.($check['detail'] ?? ''));
            }
        }
        foreach ((array) ($report['ports'] ?? []) as $port) {
            if (is_array($port) && isset($port['port'], $port['status'], $port['detail'])) {
                $said[] = AppHealth::describe($port + ['scheme' => null, 'http_code' => null, 'time' => null]);
            }
        }

        return $said === [] ? (string) ($report['error'] ?? 'nothing answered') : implode('; ', $said);
    }

    /**
     * The workload the running version had when this deploy changes it, read before anything puts it back; null when
     * the workload stays, or nothing ran before.
     */
    private function switchedFrom(): ?string
    {
        $entry = (new RoutingSnapshot($this->project))->entry();
        $was = $entry['details'][Workload::DETAIL] ?? null;
        if (! Workload::isValid($was)) {
            return null;
        }

        return $was === Workload::deployed($this->project->userModel()) ? null : $was;
    }

    /**
     * A switch whose new version failed hands back to the previous version, run as it ran; any other failure stands.
     *
     * @param  array{stdout: string, stderr: string, exit_code: ?int, previous_kept?: true}  $failed
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     */
    private function undoneSwitch(?string $switchedFrom, array $failed): array
    {
        if ($switchedFrom === null || ! empty($failed[ZeroDowntimeRedeploy::PREVIOUS_KEPT])) {
            return $failed;
        }

        return $this->previousAgain((string) $failed['stderr'], $switchedFrom) ?? $failed;
    }

    /**
     * A worker answers nothing: it succeeds once it stays running through the settle window. One that does not, on a
     * redeploy, hands back to the previous version started again, held to the same rule.
     *
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     */
    private function settledWorker(Process $process): array
    {
        $user = $this->project->userModel();
        $logger = $this->project->shell()->logger();
        $switchedFrom = $this->switchedFrom();
        $failure = $this->project->workerSettle()->failure(Workload::workerServices($user), $logger);
        if ($failure === null) {
            RoutingSnapshot::markGated($this->project->username());
            $this->project->workerRoutes()->withdraw($user, $logger);
            $this->project->appHealth()->observe();

            return self::result($process);
        }
        $this->project->appHealth()->observe();

        return $this->previousAgain($failure, $switchedFrom ?? Workload::WORKER) ?? [
            'stdout' => $process->getOutput(),
            'stderr' => $failure,
            'exit_code' => 1,
        ];
    }

    /**
     * An `up` that failed in place over a running version (a stack of several services is replaced in place) had
     * already replaced its containers: the previous version is started again, as the deploy log promised, rather
     * than the site left on 502. A first deploy, with no running version recorded, fails as it is.
     *
     * @param  array{stdout: string, stderr: string, exit_code: ?int}  $failed
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     */
    private function previousAfterFailedUp(array $failed): array
    {
        if ((new RoutingSnapshot($this->project))->entry() === null) {
            return $failed;
        }
        if (! $this->project->previousVersion()->restorable()) {
            $this->project->shell()->logger()?->warn('The previous version could not be started again: its checkout or images are no longer kept');

            return $failed;
        }

        return $this->previousAgain((string) $failed['stderr'], Workload::deployed($this->project->userModel())) ?? $failed;
    }

    /**
     * The previous version, started again when the new one did not come up, and the project left as it ran: its
     * workload, and the domain a web project keeps or a worker has none of. Null when there was none to start, or it
     * did not come up either.
     *
     * @return ?array{stdout: string, stderr: string, exit_code: int, previous_kept: true, serving: string}
     */
    private function previousAgain(string $failure, string $previousWorkload): ?array
    {
        $previous = $this->project->previousVersion();
        if (! $previous->restorable()) {
            return null;
        }
        $logger = $this->project->shell()->logger();
        $logger?->warn('Starting the previous version again');
        $again = $previous->start();
        if ($again !== null) {
            $logger?->warn("The previous version did not come back either: {$again}");

            return null;
        }
        $previousPort = RoutingSnapshot::servedPort($this->project->username());
        (new RoutingSnapshot($this->project))->routeBack();
        $this->runAgainAs($previousWorkload, $previousWorkload === Workload::WORKER ? null : $previousPort);
        $this->project->appHealth()->observe();
        $serving = $previousWorkload === Workload::WORKER
            ? 'The previous version was started again and stays running'
            : 'The previous version was started again and answers';

        return [
            'stdout' => '',
            'stderr' => "{$failure}\n{$serving}.",
            'exit_code' => 1,
            ZeroDowntimeRedeploy::PREVIOUS_KEPT => true,
            ZeroDowntimeRedeploy::SERVING => $serving,
        ];
    }

    /** The project keeps the workload its previous version runs as, on $port: a switch that failed is not half made. */
    private function runAgainAs(string $workload, ?int $port): void
    {
        $user = $this->project->userModel();
        $logger = $this->project->shell()->logger();
        $asked = $user->getWorkloadSetting();
        if ($asked !== null && $asked !== $workload) {
            $user->setWorkload($workload);
            $user->save();
            $logger?->warn("The project stays a {$workload} project: its workload is {$workload} again");
        }
        if ($workload === Workload::WORKER) {
            $this->project->workerRoutes()->withdraw($user, $logger);
        }
        DeployOutcome::of($logger)?->ranAs($workload, Workload::workerServices($user), $port);
    }

    /** A web project's worker services are given the settle window too, so the health check after it judges them up. */
    private function settleMarkedWorkers(): void
    {
        $workers = Workload::workerServices($this->project->userModel());
        if ($workers !== []) {
            $this->project->workerSettle()->failure($workers, $this->project->shell()->logger());
        }
    }

    /** @return array{stdout: string, stderr: string, exit_code: ?int} */
    private function failedUp(Process $process): array
    {
        $this->recordContainerOutput();
        $output = $process->getErrorOutput()."\n".$process->getOutput();
        $cause = $this->failedDependencyCause($output);
        if ($cause === '') {
            $cause = $this->portConflictCause($output);
        }
        if ($cause === '') {
            return self::result($process);
        }

        return [
            'stdout' => $process->getOutput(),
            'stderr' => $cause."\n".$process->getErrorOutput(),
            'exit_code' => $process->getExitCode(),
        ];
    }

    /**
     * A start that failed because a host port was already allocated: remove this project's own container
     * that still holds it, then try once more. The port is fixed by the site's rules, so a leftover that
     * Docker counts as publishing it would fail every retry the same way.
     *
     * @param  array<int, string>  $command
     */
    private function retryOnceIfPortTaken(Process $process, array $command, string $announce): Process
    {
        if ($process->getExitCode() === 0) {
            return $process;
        }
        $port = self::portAlreadyAllocated($process->getErrorOutput()."\n".$process->getOutput());
        if ($port === null) {
            return $process;
        }
        $freed = (new PortBlockers($this->project))->free($port);
        if ($freed === []) {
            return $process;
        }
        foreach ($freed as $line) {
            $this->project->shell()->logger()?->info($line.'.');
        }
        $this->project->shell()->logger()?->info("Starting the new version again, with port {$port} free");

        return $this->run($command, $announce);
    }

    /**
     * The host port Docker refused to publish, from its own error line: `Bind for 0.0.0.0:8080 failed: port is
     * already allocated` up to Docker 29.9, `failed to bind host port 127.0.0.1:42617/tcp: address already in use`
     * from there.
     */
    public static function portAlreadyAllocated(string $output): ?int
    {
        $pattern = '/Bind for \S*?:(\d+) failed: port is already allocated'
            .'|failed to bind host port (?:\S*?:)?(\d+)(?:\/(?:tcp|udp|sctp))?: address already in use/i';
        if (preg_match($pattern, $output, $m) !== 1) {
            return null;
        }

        return (int) ($m[2] ?? $m[1]);
    }

    /**
     * A container that still publishes a host port the new version wants. The engine's own leftovers
     * were removed by {@see retryOnceIfPortTaken()}, so this names whatever a person started.
     */
    private function portConflictCause(string $output): string
    {
        $port = self::portAlreadyAllocated($output);
        if ($port === null) {
            return '';
        }
        $holder = (new PortBlockers($this->project))->holderOf($port);
        if ($holder === null) {
            return "Port {$port} ".self::PORT_HELD_IN_ACCOUNT.' and no container of this project '
                .'publishes it, so the new version could not start. Another container in the account holds it: '
                .'stop it and deploy again.';
        }
        $origin = $holder['service'] === '' ? '' : " (service '{$holder['service']}' of the compose project '{$holder['project']}')";

        return "Port {$port} ".self::PORT_HELD_IN_ACCOUNT." by the container {$holder['name']}{$origin}, "
            .'so the new version could not start. Stop that container and deploy again.';
    }

    /**
     * Advisory, after the deploy has succeeded: whether the app answers ({@see AppHealth}), asked again
     * after a reroute so the verdict is about the new route, then the certificate its URL depends on ({@see AppCertificate}).
     */
    /** @return ?array<string, mixed> the last health report, null when it could not be taken */
    private function recordServingVerdict(): ?array
    {
        $this->project->alignAppPort();
        $report = $this->project->appHealth()->report();
        if ($report !== null && $this->routeToTheAnsweringPort($report)) {
            $report = $this->project->appHealth()->report();
        }
        if ($report !== null && $this->followTheProbedPortScheme($report)) {
            $report = $this->project->appHealth()->report();
        }
        $this->rememberAnsweringVersion($report);
        if ($this->healthSawAFailingContainer()) {
            $this->explainCleanExit($this->recordContainerOutput());
        }
        $this->project->appCertificate()->remember();

        return $report;
    }

    /**
     * Remembers the port a rebuild keeps while the app's ports stay as they are, and marks a version
     * that answered as kept if the deploy dies before it finishes.
     *
     * @param  array<string, mixed>|null  $report
     */
    private function rememberAnsweringVersion(?array $report): void
    {
        if ($report !== null) {
            try {
                AnsweringPort::remember($this->project, $report);
            } catch (\Throwable) {
            }
        }
        if (($report['healthy'] ?? null) === true) {
            RoutingSnapshot::markGated($this->project->username());
        }
    }

    /** @return array{stdout: string, stderr: string, exit_code: ?int} */
    private static function result(Process $process): array
    {
        return [
            'stdout' => $process->getOutput(),
            'stderr' => self::failureOutput($process),
            'exit_code' => $process->getExitCode(),
        ];
    }

    /** @return array{stdout: string, stderr: string, exit_code: int, previous_kept: true, not_started: true} */
    private static function previousKept(Process $process): array
    {
        return ZeroDowntimeRedeploy::previousKept($process->getOutput(), self::failureOutput($process), (int) $process->getExitCode());
    }

    /**
     * A Procfile `release:` line, run to completion before `up`: its failure is the deploy's, and nothing starts on
     * it. Null when none or it succeeded. Asks first whether anything runs: the release may start its dependencies.
     *
     * @param  \Closure(): void  $reload  puts back the images the ENOSPC reclaim deletes
     * @return ?array{stdout: string, stderr: string, exit_code: ?int, release_failed?: true, ran_before_release?: ?bool, previous_kept?: true}
     */
    private function runRelease(bool $skipBuild, \Closure $reload): ?array
    {
        $compose = $this->runFile();
        $service = GeneratedCompose::releaseService($compose);
        if ($service === null) {
            return null;
        }

        $ranBefore = $this->anythingRunning();
        $toBuild = $skipBuild ? [] : self::servicesToBuild($compose, $service);
        if ($toBuild !== []) {
            $failedBuild = $this->buildForRelease($toBuild, $ranBefore, $reload);
            if ($failedBuild !== null) {
                return $failedBuild;
            }
        }

        return $this->runReleaseProcess($service, $ranBefore);
    }

    /**
     * Built on its own, so a failed build is returned as a failed start, not flagged as the release's.
     * An ENOSPC is reclaimed and retried as the `up` and beginSwap() builds are; a running version keeps serving.
     *
     * @param  list<string>  $services
     * @return ?array{stdout: string, stderr: string, exit_code: ?int, previous_kept?: true}
     */
    private function buildForRelease(array $services, ?bool $ranBefore, \Closure $reload): ?array
    {
        $buildCommand = $this->composeWithLogins()->build(...$services);
        $build = $this->retryOnce(
            $this->run(
                $buildCommand,
                'Building the image the Procfile release runs in (docker compose build '.implode(' ', $services).')'
            ),
            $buildCommand,
            $reload
        );
        if ($build->getExitCode() === 0) {
            return null;
        }

        return $ranBefore === true ? self::previousKept($build) : self::result($build);
    }

    /** What a failed release printed: `docker compose run -T` keeps the task's two streams apart, and it may report on either. */
    private static function releaseOutput(Process $process): string
    {
        return trim($process->getErrorOutput()."\n".$process->getOutput());
    }

    /** @return ?array{stdout: string, stderr: string, exit_code: ?int, release_failed: true, ran_before_release: ?bool} */
    private function runReleaseProcess(string $service, ?bool $ranBefore): ?array
    {
        $process = $this->run(
            $this->composeWithLogins()->runService($service),
            "Running the Procfile release process (docker compose run {$service})"
        );
        if ($process->getExitCode() === 0) {
            return null;
        }

        return [
            'stdout' => $process->getOutput(),
            'stderr' => "The Procfile release process exited with code {$process->getExitCode()}; the new version was not started.\n"
                .self::releaseOutput($process),
            'exit_code' => $process->getExitCode(),
            self::RELEASE_FAILED => true,
            self::RAN_BEFORE_RELEASE => $ranBefore,
        ];
    }

    /**
     * The release service and every service it starts that has a build of its own.
     *
     * @param  array<mixed>  $compose
     * @return list<string>
     */
    private static function servicesToBuild(array $compose, string $service): array
    {
        $services = is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $builders = self::buildersByImage($services);
        $seen = [];
        $build = [];
        $queue = [$service];
        while ($queue !== []) {
            $name = (string) array_shift($queue);
            if (isset($seen[$name]) || ! is_array($services[$name] ?? null)) {
                continue;
            }
            $seen[$name] = true;
            if (isset($services[$name]['build'])) {
                $build[] = $name;
            } else {
                $image = ImageTransfer::normalizeImageRef($services[$name]['image'] ?? null);
                if ($image !== null && isset($builders[strtolower($image)])) {
                    $queue[] = $builders[strtolower($image)];
                }
            }
            array_push($queue, ...self::dependencyNames($services[$name]['depends_on'] ?? []));
        }

        return $build;
    }

    /**
     * The service that builds each image tag, so a dependency running the app's tag (FarmBot's `delayed_job` on
     * `farmbot_web`) has it built before the release starts it, rather than pulled from Docker Hub.
     *
     * @param  array<mixed>  $services
     * @return array<string, string> lowercase normalised image => service name
     */
    private static function buildersByImage(array $services): array
    {
        $builders = [];
        foreach ($services as $name => $definition) {
            if (! is_array($definition) || ! isset($definition['build'])) {
                continue;
            }
            $image = ImageTransfer::normalizeImageRef($definition['image'] ?? null);
            if ($image !== null) {
                $builders[strtolower($image)] ??= (string) $name;
            }
        }

        return $builders;
    }

    /** @return list<string> the services a `depends_on` names, in its list or map form */
    private static function dependencyNames(mixed $dependsOn): array
    {
        if (! is_array($dependsOn)) {
            return [];
        }
        $names = [];
        foreach ($dependsOn as $key => $value) {
            $names[] = is_int($key) ? (string) $value : (string) $key;
        }

        return $names;
    }

    private function anythingRunning(): ?bool
    {
        try {
            return $this->project->accountDaemon()->stackContainerIds(false, true, timeout: self::PS_TIMEOUT_SECONDS) !== [];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Compose as root in the account, reading the deploy's registry logins when it has any, else root's own config. */
    private function composeWithLogins(): RootAccountCompose
    {
        $configDir = $this->project->registryLogin()->configDir() ?? $this->project->shell()->dockerConfigDir();

        return $this->project->userAppCompose()->asRoot($configDir);
    }

    /**
     * On a redeploy, pulls the registry images the run file names and the account lacks while the running version
     * serves, so a missing tag fails with that version untouched. A published image is pulled again so `latest`
     * starts the newest. Null when nothing was missing or it all arrived.
     *
     * @return ?array{stdout: string, stderr: string, exit_code: int, previous_kept: true, not_started: true}
     */
    private function pullImages(): ?array
    {
        $refresh = ImageSource::isSourceOf($this->project->userModel());
        $running = ZeroDowntimeRedeploy::canonicalId($this->project, null) !== null;
        if (! $running && ! $refresh) {
            return null;
        }
        $config = ZeroDowntimeRedeploy::composeConfig($this->project);
        $services = $config === null ? [] : ZeroDowntimeRedeploy::servicesToPull($config);
        if ($services === []) {
            return null;
        }
        $process = $this->run(
            $this->composeWithLogins()->pull($services, missingOnly: ! $refresh),
            $refresh
                ? 'Pulling the newest image of each tag (docker compose pull)'
                : 'Pulling the images the new version needs while the running one serves (docker compose pull)'
        );
        if ($process->getExitCode() === 0 || ! $running) {
            return null;
        }

        return ZeroDowntimeRedeploy::previousKept(
            $process->getOutput(),
            "An image the new version needs could not be pulled; the previous version is still serving.\n".$process->getErrorOutput(),
            (int) $process->getExitCode()
        );
    }

    /**
     * A project that publishes the image it builds (`build:` beside `image:` and `pull_policy: missing`, as the
     * engine's own stack does) starts from the registry's copy of that tag when the registry has it, and is
     * built when it has not: a branch, or a version not published yet. Always asked of the registry, never
     * answered by a copy an earlier build left under the same tag, which holds that build's code, not this one's.
     */
    private function pullPublishedBuilds(): bool
    {
        $config = ZeroDowntimeRedeploy::composeConfig($this->project);
        $services = $config === null ? [] : self::publishedBuilds($config);
        if ($services === []) {
            return false;
        }
        $names = implode(', ', $services);
        $process = $this->run(
            $this->composeWithLogins()->pull($services),
            "Pulling the published image of {$names} (docker compose pull)"
        );
        if ($process->getExitCode() === 0) {
            return true;
        }
        $this->project->shell()->logger()?->info("No published image of {$names} could be pulled; building it from the project");

        return false;
    }

    /**
     * The services that build an image they also publish: `build:`, a non-empty `image:` and
     * `pull_policy: missing`. Empty unless every service that builds is one, since a single
     * `up --no-build` then starts them all.
     *
     * @param  array<string, mixed>  $compose
     * @return list<string>
     */
    public static function publishedBuilds(array $compose): array
    {
        $services = is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $published = [];
        foreach ($services as $name => $service) {
            if (! is_array($service) || ! isset($service['build'])) {
                continue;
            }
            $image = $service['image'] ?? null;
            if (! is_string($image) || trim($image) === '' || ($service['pull_policy'] ?? null) !== 'missing') {
                return [];
            }
            $published[] = (string) $name;
        }

        return $published;
    }

    /**
     * Build while the running version serves; a failed build leaves it alone.
     *
     * @return string|array{stdout: string, stderr: string, exit_code: int, previous_kept: true}
     */
    private function beginSwap(ZeroDowntimeRedeploy $swap, bool $skipBuild, \Closure $reload): string|array
    {
        $announce = 'Starting application (beside the running one, which serves until the new version answers)';
        if ($skipBuild) {
            $this->project->shell()->logger()?->info($announce);
        } else {
            $command = $this->composeWithLogins()->build();
            $process = $this->retryOnce($this->run($command, $announce.': docker compose build'), $command, $reload);
            if ($process->getExitCode() !== 0) {
                return self::previousKept($process);
            }
        }

        return $swap->begin();
    }

    /** Behind the second copy: sidecars only when they changed, the app's own services always. */
    private function replaceBehind(ZeroDowntimeRedeploy $swap, bool $forceRecreate): Process
    {
        $command = $this->composeWithLogins()->up(removeOrphans: true, build: false);
        $announce = 'Replacing the running app behind the new version (docker compose up -d)';
        $process = $this->retryOnceIfPortTaken($this->run($command, $announce), $command, $announce);
        if ($process->getExitCode() !== 0 || ! $forceRecreate) {
            return $process;
        }
        $services = $swap->generationServices();

        return $this->run(
            $this->composeWithLogins()->recreate(...$services),
            'Recreating '.implode(', ', $services).' on the new files (docker compose up -d --force-recreate)'
        );
    }

    /**
     * stderr, led by what a failed build step printed: compose keeps BuildKit's progress on stdout,
     * so stderr alone reads `exit code: 101` and every caller explaining it ends at `build-step-failed`.
     */
    public static function failureOutput(Process $process): string
    {
        $stderr = $process->getErrorOutput();
        if ($process->getExitCode() === 0) {
            return $stderr;
        }
        $step = FailureOutput::failedBuildStep($process->getOutput());

        return $step === '' ? $stderr : $step."\n".$stderr;
    }

    /**
     * A gate service that ran, failed, and left `up -d` exiting 0, which is not reported without `--wait`
     * (not passed: it also waits on health checks). One-shots still running are waited for, bounded.
     */
    private function gateFailure(): ?string
    {
        $logger = $this->project->shell()->logger();
        $runFile = $this->runFile();
        $output = $this->psOnceOneShotsFinish(self::oneShotServices($runFile), $logger);
        if ($output === null) {
            return null;
        }

        $failed = self::withoutHelpers(self::failedServices($output), $runFile, $logger);
        if ($failed === []) {
            return null;
        }

        return self::describeFailedGates($failed, $logger);
    }

    /**
     * `compose ps --all` once the one-shots stop running or ONE_SHOT_WAIT_SECONDS pass; null when it could
     * not be asked, which never counts as failed.
     *
     * @param  list<string>  $oneShots
     */
    private function psOnceOneShotsFinish(array $oneShots, ?DeployLogger $logger): ?string
    {
        $deadline = time() + self::ONE_SHOT_WAIT_SECONDS;
        $announced = false;
        while (true) {
            $output = $this->psAll();
            if ($output === null) {
                return null;
            }
            $running = self::stillRunning($output, $oneShots);
            if ($running === []) {
                return $output;
            }
            if (time() >= $deadline) {
                $logger?->warn(
                    'One-shot services still running after '.self::ONE_SHOT_WAIT_SECONDS
                    .'s, their exit code is not checked: '.implode(', ', $running)
                );

                return $output;
            }
            if (! $announced) {
                $logger?->info('Waiting for one-shot services to finish: '.implode(', ', $running));
                $announced = true;
            }
            $logger?->throwIfCancelled();
            sleep(self::ONE_SHOT_POLL_SECONDS);
        }
    }

    private function psAll(): ?string
    {
        try {
            return $this->project->accountDaemon()->stackPs(true, self::PS_TIMEOUT_SECONDS);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A failed service with no restart policy is a helper its author let exit (a `wp shell` with no
     * database to reach), not a gate: said, not failed.
     *
     * @param  array<string, int>  $failed
     * @param  array<string, mixed>  $runFile
     * @return array<string, int>
     */
    private static function withoutHelpers(array $failed, array $runFile, ?DeployLogger $logger): array
    {
        $helpers = array_flip(self::withoutRestartPolicy($runFile));
        foreach (array_intersect_key($failed, $helpers) as $service => $code) {
            $logger?->warn("Service {$service} exited with code {$code}; nothing depends on it, it publishes no port and has no restart policy, so it stays stopped");
        }

        return array_diff_key($failed, $helpers);
    }

    /** @param array<string, int> $failed */
    private static function describeFailedGates(array $failed, ?DeployLogger $logger): string
    {
        $described = [];
        foreach ($failed as $service => $code) {
            $logger?->info("Service {$service} exited with code {$code}; the deploy is not successful");
            $described[] = "{$service} (exit {$code})";
        }

        return 'A service exited non-zero after the stack came up: '.implode(', ', $described);
    }

    /**
     * Services that exited non-zero, name => exit code, from `docker compose ps --format json`.
     * Only `exited`: running, restarting or created has reported nothing yet, and exit 0 did its job.
     *
     * @return array<string, int>
     */
    public static function failedServices(string $psOutput): array
    {
        $failed = [];
        foreach (self::psRows($psOutput) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $state = strtolower((string) ($row['State'] ?? ''));
            $code = $row['ExitCode'] ?? null;
            $name = (string) ($row['Service'] ?? $row['Name'] ?? '');
            if ($name !== '' && $state === 'exited' && is_int($code) && $code !== 0) {
                $failed[$name] = $code;
            }
        }

        return $failed;
    }

    /**
     * Services the run file gives `restart: "no"` and no published port: a
     * one-shot, whether its author said so or the hardener worked it out.
     *
     * @param  array<string, mixed>  $compose
     * @return list<string>
     */
    public static function oneShotServices(array $compose): array
    {
        $names = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            if (! is_array($service) || ! empty($service['ports'])) {
                continue;
            }
            $restart = $service['restart'] ?? null;
            if ($restart === false || (is_string($restart) && strtolower(trim($restart)) === 'no')) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * Services the run file gives no restart policy at all: they publish no port and nothing depends
     * on them, so the hardener left them as written ({@see ServiceHardener::withRestartPolicy()}).
     *
     * @param  array<string, mixed>  $compose
     * @return list<string>
     */
    public static function withoutRestartPolicy(array $compose): array
    {
        $names = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            if (is_array($service) && in_array($service['restart'] ?? null, [null, ''], true)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * Which of $services `docker compose ps` still shows running.
     *
     * @param  list<string>  $services
     * @return list<string>
     */
    public static function stillRunning(string $psOutput, array $services): array
    {
        $running = [];
        foreach (self::psRows($psOutput) as $row) {
            $name = (string) ($row['Service'] ?? '');
            if (in_array($name, $services, true) && strtolower((string) ($row['State'] ?? '')) === 'running') {
                $running[] = $name;
            }
        }

        return array_values(array_unique($running));
    }

    /**
     * `docker compose ps --format json` rows: one JSON array or one object
     * per line, depending on the compose version.
     *
     * @return list<array<mixed>>
     */
    private static function psRows(string $psOutput): array
    {
        $whole = json_decode(trim($psOutput), true);
        if (is_array($whole) && array_is_list($whole)) {
            return array_values(array_filter($whole, 'is_array'));
        }
        $rows = [];
        foreach (preg_split('/\R/', $psOutput) ?: [] as $line) {
            $decoded = json_decode(trim($line), true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> the run file, empty when it cannot be read */
    private function runFile(): array
    {
        try {
            $raw = $this->project->system()->filesystem()->fileGetContents(
                $this->project->userAppComposeFileToRun()
            );
            $compose = ComposeYaml::parse((string) $raw);
        } catch (\Throwable) {
            return [];
        }

        return is_array($compose) ? $compose : [];
    }

    /**
     * Reclaims first, since its prune removes every image no container uses, including a base just fetched
     * that Docker Hub does not have (panelalpha/*); the preloads then put back what the run file names, and the
     * shared base its generated Dockerfile starts FROM ({@see ImageSeeding::preloadBuiltBases()}).
     *
     * @throws \Exception
     */
    private function preloadImages(
        ?string $strategy,
        ?string $runtime,
        bool $skipBuild,
        ?string $resolvedImage = null,
        bool $afterReclaim = false
    ): void {
        $innerDocker = $this->project->innerDocker();
        if (! $afterReclaim && ! DeployCompose::skipReclaimBeforeBuild($strategy, $runtime)) {
            $innerDocker->reclaimStorageIfNeeded();
        }

        if (DeployCompose::servedFromHostBuild($strategy, $runtime)) {
            $this->compileOnHost($afterReclaim);
            $this->ensureServingImages($innerDocker);
        } else {
            $this->ensureResolvedImage($innerDocker, $resolvedImage);
            if (! $skipBuild) {
                $innerDocker->preloadFrameworkBaseImages($strategy, $runtime);
            }
        }
        $innerDocker->preloadComposeImages($this->project->userAppComposeFileToRun());
    }

    private function ensureResolvedImage(InnerDocker $innerDocker, ?string $image): void
    {
        if ($image !== null && $image !== '') {
            $innerDocker->ensureImage($image);
        }
    }

    /**
     * The images what the build turned out to be runs on, read once the serving side is written: nginx for a static
     * site, the Node image for a Node process, and the recipe's own.
     */
    private function ensureServingImages(InnerDocker $innerDocker): void
    {
        $model = $this->project->userModel();
        $strategy = $model->getDeployStrategy();
        $this->ensureResolvedImage($innerDocker, $model->getDeployImage());
        if ($model->getDeployRuntime() === PlatformManifest::RUNTIME_NGINX) {
            $innerDocker->ensureCurrentImage(Images::NGINX_IMAGE);
        } elseif (HostRunProject::isNode($strategy) || StandaloneNodeServe::isStandaloneStrategy($strategy)) {
            $innerDocker->ensureCurrentImage(Images::nodeImage($this->project->userAppDirPath()));
        }
    }

    /**
     * The build, then its serving side from what it wrote. Not again after the ENOSPC reclaim: only images are gone, and
     * the compile's output and serving files live in the account's files.
     */
    private function compileOnHost(bool $afterReclaim): void
    {
        if (! $afterReclaim) {
            $this->project->strategy()->serveBuilt($this->project->hostCompile()->run());
        }
    }

    /**
     * The one retry a failed build gets: after an ENOSPC reclaim, or else after a download that failed mid-build.
     *
     * @param  list<string>  $command
     * @param  \Closure(): void  $preload  puts back the images the reclaim deletes
     */
    private function retryOnce(Process $process, array $command, \Closure $preload): Process
    {
        $retried = $this->retryOnceIfDiskFull($process, $command, $preload);

        return $retried !== $process ? $retried : $this->retryOnceIfDownloadFailed($process, $command);
    }

    /**
     * Builds once more when the build failed on a download that usually succeeds the next time (next/font/google
     * fetches each font file once, and one failed request fails `next build`). BuildKit keeps every finished
     * layer, so only the failed step runs again.
     *
     * @param  list<string>  $command
     */
    private function retryOnceIfDownloadFailed(Process $process, array $command): Process
    {
        if ($process->getExitCode() === 0) {
            return $process;
        }
        $rule = DeployFailureExplainer::match($process->getErrorOutput()."\n".$process->getOutput())['rule'] ?? null;
        if (! in_array($rule, self::FLAKY_DOWNLOAD_RULES, true)) {
            return $process;
        }

        $this->project->shell()->logger()?->info(
            'A download during the build failed ('.$rule.'); building once more'
        );
        Telemetry::signal(
            $this->project->userModel()->username,
            'download-retry',
            'A download during the build failed ('.$rule.'); built once more'
        );

        return $this->run($command);
    }

    /**
     * Reclaims and retries once when the build hit ENOSPC; the prune takes every base no container
     * holds, and panelalpha/* exists on no registry compose would ask, so $preload puts them back.
     *
     * @param  list<string>  $command
     * @param  \Closure(): void  $preload  puts back the images the reclaim deletes
     */
    private function retryOnceIfDiskFull(Process $process, array $command, \Closure $preload): Process
    {
        $innerDocker = $this->project->innerDocker();
        if (! self::isReclaimableDiskFull($process, $innerDocker)) {
            return $process;
        }

        $this->project->shell()->logger()?->info(
            'Build hit ENOSPC; reclaiming inner Docker cache and retrying once'
        );
        Telemetry::signal(
            $this->project->userModel()->username,
            'enospc-retry',
            'Build hit ENOSPC; reclaimed the inner Docker cache and retried once'
        );
        $innerDocker->reclaimStorage(true);
        $preload();

        return $this->run($command);
    }

    private static function isReclaimableDiskFull(Process $process, InnerDocker $innerDocker): bool
    {
        return $process->getExitCode() !== 0
            && DindBuildStorage::isDiskFullError($process->getErrorOutput()."\n".$process->getOutput())
            && $innerDocker->canAggressivelyReclaim();
    }

    /**
     * What the containers compose gave up on printed, to lead the failure instead of `dependency failed to start`.
     * Empty when compose named none, or their output could not be read.
     */
    private function failedDependencyCause(string $composeOutput): string
    {
        $shell = $this->project->shell();
        $described = [];
        foreach (DependencyFailure::failed($composeOutput) as $failed) {
            $logs = $this->failedDependencyLogs($failed['kind'], $failed['name']);
            $inspect = $failed['kind'] === 'container' ? $this->failedDependencyInspect($failed['name']) : null;
            $health = is_array($inspect['State']['Health'] ?? null) ? $inspect['State']['Health'] : null;
            $probe = $failed['state'] === DependencyFailure::UNHEALTHY ? DependencyFailure::probe($health) : '';
            $cause = DependencyFailure::cause($logs, $failed['state'] !== DependencyFailure::UNHEALTHY);
            $line = DependencyFailure::describe($failed['name'], $failed['state'], $cause, $probe, DependencyFailure::memoryKill($inspect));
            $shell->logger()?->info($line);
            $described[] = $line;
        }

        return implode("\n", $described);
    }

    /** The last lines a failed container or compose service printed; empty when they could not be read. */
    private function failedDependencyLogs(string $kind, string $name): string
    {
        try {
            return $kind === 'container'
                ? $this->project->accountDaemon()->logTail($name, self::FAILURE_LOG_LINES, self::FAILURE_LOG_TIMEOUT_SECONDS)
                : $this->failedServiceLogs($name);
        } catch (\Throwable) {
            return '';
        }
    }

    /** The last lines of each of the service's containers, laid out as `docker compose logs` prints them. */
    private function failedServiceLogs(string $service): string
    {
        $daemon = $this->project->accountDaemon();
        $tails = [];
        foreach ($daemon->stackContainers(true, false, $service, self::FAILURE_LOG_TIMEOUT_SECONDS) as $container) {
            $tails[] = [
                ltrim((string) ($container['Names'][0] ?? ''), '/'),
                $daemon->logTail((string) $container['Id'], self::FAILURE_LOG_LINES, self::FAILURE_LOG_TIMEOUT_SECONDS, true),
            ];
        }

        return ComposeLogLayout::of($tails);
    }

    /**
     * The container's `docker inspect`, for its health check and whether the kernel killed it for memory; null when it
     * could not be read.
     *
     * @return array<string, mixed>|null
     */
    private function failedDependencyInspect(string $container): ?array
    {
        try {
            $inspect = $this->project->accountDaemon()->container($container, self::FAILURE_LOG_TIMEOUT_SECONDS);
        } catch (\Throwable) {
            return null;
        }

        return is_array($inspect) ? $inspect : null;
    }

    private function healthSawAFailingContainer(): bool
    {
        return $this->healthSawARestartLoop() || AppHealth::sawServerError($this->project->userModel()->getDetails());
    }

    /**
     * The site was routed before anything ran, to a service's lowest port when nothing told them apart, or a
     * rebuild kept it on another. When the probe finds no page there and one on exactly one other, it goes there.
     *
     * @param  array<string, mixed>  $report
     */
    private function routeToTheAnsweringPort(array $report): bool
    {
        $model = $this->project->userModel();
        $routed = $model->getAppPort();
        try {
            $composePaths = $this->project->userAppComposeFilesForPorts();
            $env = $this->project->environment()->forPortDetection();
            $primary = DetectAppPort::detectAllPorts($composePaths, $env)['primary'] ?? null;
            $better = self::betterRoute(
                ComposePortScan::choiceOf($composePaths, $env),
                $primary,
                Networking::recipeComposePort($model),
                $routed,
                is_array($report['ports'] ?? null) ? $report['ports'] : []
            );
        } catch (\Throwable $e) {
            return false;
        }
        if ($better === null) {
            return false;
        }

        $this->project->networking()->routeTo($model, $better['port']);
        $logger = $this->project->shell()->logger();
        $logger?->info("Routed the site to {$better['port']} instead of {$routed}: {$better['reason']}");
        DeployOutcome::of($logger)?->listensOn($better['port']);

        return true;
    }

    /**
     * Remember the scheme the routed port answered over, and route over it. An app that terminates TLS on its own
     * port gets a 502 when proxied over plain http; the health probe measures it for repositories that declare no
     * `port_scheme`, and a later probe that finds plain http drops it again.
     *
     * @param  array<string, mixed>  $report
     */
    private function followTheProbedPortScheme(array $report): bool
    {
        $model = $this->project->userModel();
        $routed = $model->getAppPort();
        if ($routed === null || $model->getDeclaredAppPortScheme() !== null) {
            return false;
        }
        $scheme = self::probedPortScheme($routed, $report['ports'] ?? []);
        if ($scheme === null) {
            return false;
        }
        $probed = $scheme === 'https' ? 'https' : null;
        if ($model->getProbedAppPortScheme() === $probed) {
            return false;
        }

        $model->setProbedAppPortScheme($probed);
        $model->save();
        $this->project->shell()->logger()?->info($probed === 'https'
            ? "The application answers only over https on port {$routed}; the site proxies to it over https"
            : "The application answers over http on port {$routed}; the site proxies to it over http");
        $this->project->networking()->applyRoutes($model, $routed);

        return true;
    }

    /**
     * The scheme the probe's answer for $port came over: 'https' when the app spoke TLS there
     * only (http got nothing back, {@see AppHealth::probeScript()}), 'http' when plain http
     * answered, null when the port did not answer or was not probed.
     *
     * @param  list<array<string, mixed>>  $results  the health probe's per-port results
     */
    public static function probedPortScheme(int $port, array $results): ?string
    {
        foreach ($results as $result) {
            if ((int) ($result['port'] ?? 0) !== $port) {
                continue;
            }
            $scheme = $result['scheme'] ?? null;

            return $scheme === 'https' ? 'https' : ($scheme === 'http' ? 'http' : null);
        }

        return null;
    }

    /**
     * The rule itself: only a `lowest` guess whose routed port, the guess or the equal a rebuild kept, did not bear
     * it out (no answer, or 4xx/5xx), and only to the one other port of the guess that answered 2xx/3xx.
     *
     * @param  array{reason: string, alternatives: list<int>}|null  $choice
     * @param  list<array<string, mixed>>  $results  the health probe's per-port results
     * @return array{port: int, reason: string}|null
     */
    public static function betterRoute(?array $choice, ?int $primary, ?int $recipePort, ?int $routed, array $results): ?array
    {
        if ($choice === null || $choice['reason'] !== ComposePortScan::CHOSEN_LOWEST
            || $recipePort !== null || $primary === null) {
            return null;
        }
        $equals = array_values(array_unique([$primary, ...$choice['alternatives']]));
        if (! in_array($routed, $equals, true)) {
            return null;
        }

        $codes = self::probedCodes($results);
        $routedCode = $codes[$routed] ?? null;
        if (self::servesAPage($routedCode)) {
            return null;
        }

        $answering = array_values(array_filter(
            array_diff($equals, [$routed]),
            static fn (int $port): bool => self::servesAPage($codes[$port] ?? null)
        ));
        if (count($answering) !== 1) {
            return null;
        }
        $port = $answering[0];
        $was = $routedCode === null ? "{$routed} did not answer" : "{$routed} answered {$routedCode}";

        return ['port' => $port, 'reason' => "{$was}, {$port} answered {$codes[$port]}"];
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @return array<int, int|null> port => HTTP code, null when it did not answer
     */
    private static function probedCodes(array $results): array
    {
        $codes = [];
        foreach ($results as $result) {
            if (is_array($result) && is_int($result['port'] ?? null)) {
                $codes[$result['port']] = is_int($result['http_code'] ?? null) && $result['http_code'] > 0 ? $result['http_code'] : null;
            }
        }

        return $codes;
    }

    private static function servesAPage(?int $code): bool
    {
        return $code !== null && $code >= 200 && $code < 400;
    }

    /** A restart loop, or a container that is up and silent: either printed why. */
    private function healthSawARestartLoop(): bool
    {
        $details = $this->project->userModel()->getDetails();
        foreach ((array) ($details[AppHealth::DETAIL_CHECKS] ?? []) as $check) {
            if (is_array($check) && in_array($check['id'] ?? null, [AppHealth::CHECK_RESTART_LOOPING, SilentPortCheck::ID], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return ?string what was logged, empty when the containers printed nothing, null when it could not be read */
    private function recordContainerOutput(): ?string
    {
        $logger = $this->project->shell()->logger();
        if ($logger === null) {
            return null;
        }

        $tail = $this->containerLogTail();
        if ($tail === null) {
            return null;
        }
        $output = trim($tail);
        if ($output === '') {
            return '';
        }

        $logger->info('Container output at the point of failure:');
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (trim($line) !== '') {
                $logger->info($line);
            }
        }

        return $output;
    }

    /**
     * A clean-exit restart loop whose output is the program's own help page is a start command without its server
     * command ({@see CliUsage}); one that printed nothing, of a repository that is a library, is a package with nothing
     * to run ({@see LibraryExit}). The remembered check says so, and with it the deploy's warning and its telemetry.
     * Never throws: the output is already in the log.
     */
    private function explainCleanExit(?string $output): void
    {
        $logger = $this->project->shell()->logger();
        if ($output === null || $logger === null) {
            return;
        }
        try {
            $user = $this->project->userModel();
            $checks = (array) ($user->getDetails()[AppHealth::DETAIL_CHECKS] ?? []);
            $explained = AppHealth::withCliUsage($checks, $output)
                ?? AppHealth::withLibraryExit($checks, $output, $this->deployedALibrary($user, $logger));
            if ($explained === null) {
                return;
            }
            $user->setDetails([AppHealth::DETAIL_CHECKS => $explained['checks']]);
            $user->save();
            $logger->warn($explained['sentence']);
        } catch (\Throwable $e) {
            Log::debug('Could not explain the clean-exit restart loop: '.$e->getMessage());
        }
    }

    private function deployedALibrary(User $user, DeployLogger $logger): bool
    {
        $checkout = ProjectContext::at($this->project->userAppDirPath(), $user->getGitRepo());

        return LibraryExit::isLibrary($checkout, DeployOutcome::of($logger)?->read()['actual'] ?? null);
    }

    private function containerLogTail(): ?string
    {
        try {
            return $this->project->shell()->execAsUserQuiet(
                $this->project->userAppCompose()->logTail(self::FAILURE_LOG_LINES),
                [],
                self::FAILURE_LOG_TIMEOUT_SECONDS
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The account can write its compose files while an earlier step pulls or builds, so each command checks them again.
     *
     * @param  list<string>  $command  a `docker compose` command that reads them
     *
     * @throws DeployCancelledException
     * @throws \RuntimeException when they reach what hosting does not allow
     */
    private function run(array $command, string $announce = 'Starting application (docker compose up -d)'): Process
    {
        $this->project->environment()->refuseEscapingComposeFiles();
        $shell = $this->project->shell();
        $logger = $shell->logger();
        if ($logger === null) {
            return $shell->runProcess($command, [], self::COMPOSE_TIMEOUT_SECONDS);
        }

        $logger->throwIfCancelled();
        $logger->info($announce);
        $process = $shell->streamProcess(
            $shell->wrap($command),
            [],
            self::COMPOSE_TIMEOUT_SECONDS,
            $logger
        );
        $logger->throwIfCancelled();

        return $process;
    }
}
