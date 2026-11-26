<?php

namespace App\System\Project\Dind;

use App\Exceptions\BuildStalledException;
use App\Exceptions\DeployCancelledException;
use App\Exceptions\DiskLimitException;
use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Lib\Deploy\Dind\DindEngine;
use App\System;
use App\System\Privileged;
use App\System\Privileged\RootAccountCompose;
use App\System\Privileged\RootAccountContainer;
use App\System\Privileged\RootCompose;
use App\System\Project\Dind as DindProject;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Command execution inside an account's DinD container, through the host daemon's Engine API.
 */
final class ShellOperations
{
    /** Env var (dind exec) and label (host docker run) a watched step is tagged with. */
    public const STEP_ENV = 'PANELALPHA_STEP';

    public const STEP_LABEL = 'panelalpha.step';

    /** Root's Docker client config in the account, in the home; see {@see wrap()}. */
    public const DOCKER_CONFIG_DIR = '.panelalpha-docker';

    /** Exit code of a shell command its timeout killed, as coreutils `timeout` reports it. */
    public const SHELL_TIMED_OUT_EXIT = 124;

    /** Seconds a timed-out shell command gets between SIGTERM and SIGKILL. */
    private const SHELL_KILL_GRACE = 5;

    /** Seconds a follow gets to end once stopped. */
    private const FOLLOW_STOP_MARGIN = 5;

    /** Seconds the host waits past that grace, so the in-container `timeout` always ends the command first. */
    private const SHELL_HOST_MARGIN = 10;

    /**
     * CPU, in `docker stats` percent (100 = one core), above which a silent
     * step counts as working. An idle DinD reads 0-2%; one rustc reads ~100.
     */
    private const BUSY_CPU_PERCENT = 20.0;

    /**
     * Runs inside dind: uptime and CPU time of the whole cgroup, two seconds apart. Under sysbox
     * `docker stats` reads only init.scope, while BuildKit steps run in a sibling cgroup.
     */
    private const CGROUP_CPU_SCRIPT = 'u() { echo "$(cut -d" " -f1 /proc/uptime) $(sed -n "s/^usage_usec //p" /sys/fs/cgroup/cpu.stat)"; }; '
        .'echo "$(u)"; sleep 2; echo "$(u)"';

    /**
     * Reads inside dind: what the whole cgroup has used so far, in CPU microseconds and in
     * bytes of block I/O. Both only grow, so two readings tell work from silence; `sed` and
     * `tr` are there wherever the scripts above run.
     */
    private const CGROUP_WORK_SCRIPT = 'echo "$(sed -n "s/^usage_usec //p" /sys/fs/cgroup/cpu.stat) '
        .'$(for v in $(tr " " "\\n" < /sys/fs/cgroup/io.stat 2>/dev/null | sed -n "s/^[rw]bytes=//p"); do t=$((t + v)); done; echo $((t + 0)))"';

    /** Runs inside dind: TERM, then KILL, every process carrying the tag ($1) in its env. */
    private const KILL_TAGGED_SCRIPT = 'for sig in TERM KILL; do '
        .'for d in /proc/[0-9]*; do '
        .'tr "\0" "\n" < "$d/environ" 2>/dev/null | grep -qxF "$1" && kill -s $sig "${d#/proc/}" 2>/dev/null; '
        .'done; [ $sig = TERM ] && sleep 3; done; true';

    /** A hook's shell needs these itself; a project env var of the same name is not exported to it. */
    private const HOOK_RESERVED_ENV = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'PWD', 'IFS', 'BASH_ENV', 'ENV'];

    public function __construct(
        private DindProject $project,
    ) {}

    public function logger(): ?DeployLogger
    {
        try {
            $logger = DeployLogger::current($this->project->username());
        } catch (\Throwable $e) {
            return null;
        }
        if ($logger === null || $logger->isRunning()) {
            return $logger;
        }
        if ($this->isWindingDownAfterCancel($logger)) {
            return $logger;
        }

        return null;
    }

    /** A cancelled deploy makes every command throw until it has finished or its process is gone. */
    private function isWindingDownAfterCancel(DeployLogger $logger): bool
    {
        return $logger->isCancelled() && ! $logger->isFinished() && DeployLogger::isLockedFor($this->project->username());
    }

    /**
     * A compose or buildx line runs from the broker against the account's daemon ({@see RootAccountCompose}),
     * anything else in the account's container. Root's DOCKER_CONFIG is in the home: unmapped root cannot enter /root.
     *
     * @param  list<string>  $cmd
     * @return list<string>
     *
     * @throws \InvalidArgumentException for a line running either client that the broker does not run
     */
    public function wrap(array $cmd, bool $asUser = false): array
    {
        if (RootAccountCompose::isRunRequest($cmd)) {
            return $cmd;
        }
        if (! $asUser && ($cmd[0] ?? null) === 'su') {
            return $this->container()->exec($cmd);
        }
        $client = $this->accountClient($cmd, $asUser ? [] : ['DOCKER_CONFIG' => $this->dockerConfigDir()], ! $asUser);
        if ($client !== null) {
            return $client;
        }
        if ($asUser) {
            return $this->container()->exec($cmd, (string) $this->project->userModel()->getChownString());
        }

        return $this->container()->exec($cmd, environment: ['DOCKER_CONFIG' => $this->dockerConfigDir()]);
    }

    /**
     * The broker's run of a compose or buildx line, null for a line that runs neither. Either client run any other
     * way is refused, as in the account's container it would reach the daemon around the broker.
     *
     * @param  list<string>  $cmd
     * @param  array<string, string>  $environment
     * @return ?list<string>
     */
    private function accountClient(array $cmd, array $environment = [], bool $asRoot = false): ?array
    {
        $client = $this->accountCompose()->forCommand($cmd, $environment, $asRoot);
        if ($client === null && self::runsDockerClient($cmd)) {
            throw new \InvalidArgumentException('Refusing to run '.json_encode(implode(' ', $cmd), JSON_UNESCAPED_SLASHES)
                .' in the account\'s container: a docker compose or docker buildx build line runs from the root broker,'
                .' with docker first, after an optional env NAME=value ...');
        }

        return $client;
    }

    /** @param  list<string>  $cmd */
    private static function runsDockerClient(array $cmd): bool
    {
        foreach ($cmd as $at => $word) {
            if (basename($word) === 'docker' && in_array($cmd[$at + 1] ?? null, ['compose', 'buildx'], true)) {
                return true;
            }
        }

        return false;
    }

    public function dockerConfigDir(): string
    {
        return rtrim($this->project->homeDirPath(), '/').'/'.self::DOCKER_CONFIG_DIR;
    }

    /**
     * @param  list<string>  $cmd
     */
    public function execQuiet(array $cmd, array $env = [], int $timeout = 600): string
    {
        return $this->project->system()->exec($this->wrap($cmd), $env, $timeout);
    }

    /**
     * execQuiet() that the deploy's cancel stops at once instead of when the command ends.
     *
     * @param  list<string>  $cmd
     *
     * @throws DeployCancelledException
     */
    public function execQuietUntilCancelled(array $cmd, DeployLogger $logger, int $timeout = 600): string
    {
        $logger->throwIfCancelled();
        $process = $this->project->system()->runProcessWithCallbacks(
            $this->wrap($cmd),
            [],
            $timeout,
            fn (Process $process) => self::stopOnCancel($process, $logger),
        );
        $logger->throwIfCancelled();
        if (! $process->isSuccessful()) {
            throw DockerErrorException::orPlainFailure($process->getErrorOutput() ?: $process->getOutput());
        }

        return $process->getOutput();
    }

    private static function stopOnCancel(Process $process, DeployLogger $logger): void
    {
        while ($process->isRunning()) {
            if ($logger->isCancelled()) {
                $process->stop(0);

                return;
            }
            $process->checkTimeout();
            usleep(250_000);
        }
    }

    /**
     * @param  list<string>  $cmd
     */
    public function execAsUserQuiet(array $cmd, array $env = [], int $timeout = 600): string
    {
        return $this->execQuiet($this->asAccountUser($cmd), $env, $timeout);
    }

    /**
     * @param  list<string>  $cmd
     * @return list<string>
     */
    private function asAccountUser(array $cmd): array
    {
        $client = $this->accountClient($cmd);
        if ($client !== null) {
            return $client;
        }
        $username = $this->project->username();
        $cmdStr = implode(' ', array_map('escapeshellarg', $cmd));

        return ['su', '-s', '/bin/bash', $username, '-c', $cmdStr];
    }

    /**
     * @param  list<string>  $cmd
     */
    public function exec(array $cmd, array $env = [], int $timeout = 600): string
    {
        $cmd = $this->wrap($cmd);
        $logger = $this->logger();
        if ($logger === null) {
            return $this->project->system()->exec($cmd, $env, $timeout);
        }

        $logger->throwIfCancelled();
        $process = $this->streamProcess($cmd, $env, $timeout, $logger);
        if ($logger->isCancelled()) {
            throw new DeployCancelledException('Deployment cancelled by user');
        }
        if (! $process->isSuccessful()) {
            throw DockerErrorException::orPlainFailure($process->getErrorOutput() ?: $process->getOutput());
        }

        return $process->getOutput();
    }

    /**
     * @param  list<string>  $cmd
     */
    public function execAsUser(array $cmd, array $env = [], int $timeout = 600): string
    {
        return $this->exec($this->asAccountUser($cmd), $env, $timeout);
    }

    /**
     * Run as the account user for at most $seconds, streaming output to $onOutput; $onIdle runs after every
     * $idleSeconds without output. A throw from either callback stops the run and is rethrown.
     *
     * @param  list<string>  $cmd
     * @param  callable(string, string): void  $onOutput
     * @param  ?callable(): void  $onIdle
     */
    public function followAsUser(array $cmd, int $seconds, callable $onOutput, ?callable $onIdle = null, int $idleSeconds = 2): void
    {
        $lastOutput = microtime(true);
        $output = function (string $type, string $data) use ($onOutput, &$lastOutput): void {
            $lastOutput = microtime(true);
            $onOutput($type, $data);
        };

        $this->project->system()->runProcessWithCallbacks(
            $this->wrap($this->asAccountUser($cmd)),
            [],
            $seconds + self::FOLLOW_STOP_MARGIN,
            self::pollUntil(microtime(true) + $seconds, $output, $onIdle, $idleSeconds, $lastOutput),
            $output,
        );
    }

    /**
     * Polls instead of Process::wait(), which returns only when output arrives while a quiet service
     * may print nothing for minutes; so it also reads the output itself and hands it to $output.
     *
     * @param  callable(string, string): void  $output
     * @param  ?callable(): void  $onIdle
     * @return \Closure(Process): void
     */
    private static function pollUntil(float $deadline, callable $output, ?callable $onIdle, int $idleSeconds, float &$lastOutput): \Closure
    {
        return function (Process $process) use ($deadline, $output, $onIdle, $idleSeconds, &$lastOutput): void {
            try {
                do {
                    $running = $process->isRunning();
                    self::forwardIncrementalOutput($process, $output);
                    if ($running && microtime(true) >= $deadline) {
                        $process->stop(self::FOLLOW_STOP_MARGIN);

                        return;
                    }
                    if ($running && $onIdle !== null && microtime(true) - $lastOutput >= $idleSeconds) {
                        $lastOutput = microtime(true);
                        $onIdle();
                    }
                    if ($running) {
                        usleep(100_000);
                    }
                } while ($running);
            } catch (\Throwable $e) {
                $process->stop(self::FOLLOW_STOP_MARGIN);
                throw $e;
            }
        };
    }

    /** @param callable(string, string): void $output */
    private static function forwardIncrementalOutput(Process $process, callable $output): void
    {
        $out = $process->getIncrementalOutput();
        $err = $process->getIncrementalErrorOutput();
        $process->clearOutput()->clearErrorOutput();
        if ($out !== '') {
            $output(Process::OUT, $out);
        }
        if ($err !== '') {
            $output(Process::ERR, $err);
        }
    }

    /**
     * execAsUser() with the project's env vars exported, so a recipe hook can check them. The values
     * go through a 0600 file in the home, never argv or the deploy log.
     *
     * @param  list<string>  $cmd
     */
    public function execAsUserWithProjectEnv(array $cmd, int $timeout = 600): string
    {
        $user = $this->project->userModel();
        $lines = self::hookEnvLines($user->getEnvVars());
        if ($lines === []) {
            return $this->execAsUser($cmd, [], $timeout);
        }

        $path = rtrim($this->project->homeDirPath(), '/').'/.panelalpha-hook-env-'.bin2hex(random_bytes(8));
        $this->project->system()->filesystem()->writeFileReplacingPath(
            $path,
            implode("\n", $lines)."\n",
            $user->getChownString() ?: $this->project->username(),
            '600',
        );
        try {
            return $this->execAsUser(
                ['bash', '-c', 'set -a && . "$1" && set +a && shift && exec "$@"', 'hook-env', $path, ...$cmd],
                [],
                $timeout,
            );
        } finally {
            $this->removeHookEnvFile($path);
        }
    }

    /**
     * Shell assignments for every env var a hook's shell does not reserve for itself.
     *
     * @param  array<string, string>  $envVars
     * @return list<string>
     */
    private static function hookEnvLines(array $envVars): array
    {
        $lines = [];
        foreach ($envVars as $key => $value) {
            if (! in_array($key, self::HOOK_RESERVED_ENV, true)) {
                $lines[] = $key.'='.escapeshellarg((string) $value);
            }
        }

        return $lines;
    }

    /** Best effort: the hook's own outcome matters more, and the file is the account's own, 0600. */
    private function removeHookEnvFile(string $path): void
    {
        try {
            $this->execQuiet(['rm', '-f', $path]);
        } catch (\Throwable) {
        }
    }

    /**
     * One command line as the account user, reported rather than thrown: a command its
     * timeout killed is exit code 124 with whatever it printed before.
     *
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    public function runShellCommand(string $command, ?string $cwd = null, int $timeout = 300): array
    {
        try {
            $process = $this->runShellAsUser($command, $cwd, $timeout);
        } catch (ProcessTimedOutException $e) {
            return self::shellResult($e->getProcess(), self::SHELL_TIMED_OUT_EXIT);
        }

        return self::shellResult($process, $process->getExitCode() ?? self::SHELL_TIMED_OUT_EXIT);
    }

    /**
     * The timeout runs inside the account, so the command reports 124 there; the host only waits longer as a
     * backstop, and its own kill ends the command too.
     */
    public function runShellAsUser(string $command, ?string $cwd = null, int $timeout = 300): Process
    {
        $username = $this->project->username();

        return $this->project->system()->runProcess(
            $this->wrap(['su', '-s', '/bin/bash', '-l', $username, '-c', self::timedShellCommand(self::composeShellCommand($command, $cwd), $timeout)]),
            [],
            $timeout + self::SHELL_KILL_GRACE + self::SHELL_HOST_MARGIN
        );
    }

    /**
     * `timeout` signals its whole process group, so background jobs and pipelines
     * end with the command instead of outliving the request.
     */
    public static function timedShellCommand(string $command, int $timeout): string
    {
        return 'exec timeout -k '.self::SHELL_KILL_GRACE.' '.$timeout.' bash -c '.escapeshellarg($command);
    }

    /**
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    private static function shellResult(Process $process, int $exitCode): array
    {
        return [
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
            'exit_code' => $exitCode,
        ];
    }

    public static function composeShellCommand(string $command, ?string $cwd = null): string
    {
        if ($cwd === null || $cwd === '') {
            return $command;
        }

        return 'cd '.escapeshellarg($cwd).' && '.$command;
    }

    /**
     * @param  list<string>  $cmd
     */
    public function runProcess(array $cmd, array $env = [], int $timeout = 600): Process
    {
        return $this->project->system()->runProcess($this->wrap($cmd), $env, $timeout);
    }

    /**
     * @param  list<string>  $cmd
     */
    public function runProcessAsUser(array $cmd, array $env = [], int $timeout = 600): Process
    {
        return $this->project->system()->runProcess($this->wrap($cmd, true), $env, $timeout);
    }

    /**
     * A stalled, disk-limited or cancelled step is also stopped in the account's container by its tag, since killing
     * the host exec does not reach it; the broker stops a docker client once its caller is gone.
     *
     * @param  list<string>  $cmd
     */
    public function streamProcess(array $cmd, array $env, int $timeout, DeployLogger $logger): Process
    {
        $idle = (int) config('deploy.step_idle_timeout', 900);
        $diskFull = $this->diskLimitProbe();
        $tag = $idle > 0 || $diskFull !== null ? bin2hex(random_bytes(6)) : null;
        $watchdog = null;
        if ($tag !== null) {
            $label = self::stepLabel($cmd);
            $cmd = $this->tagStep($cmd, $tag);
            $watchdog = $this->stepWatchdog($cmd, $tag, $idle, $label, $diskFull);
        }

        $process = $this->runWatched($cmd, $env, $timeout, $logger, $watchdog, $tag);

        if ($tag !== null && $logger->isCancelled()) {
            $this->stopTaggedStep($cmd, $tag);
        }

        return $process;
    }

    /**
     * A step a cancel's signal ended comes back as finished, so {@see streamProcess()} still stops it by its tag.
     *
     * @param  list<string>  $cmd
     */
    private function runWatched(array $cmd, array $env, int $timeout, DeployLogger $logger, ?StepWatchdog $watchdog, ?string $tag): Process
    {
        try {
            $process = $this->runLogged($cmd, $env, $timeout, $logger, $watchdog);
        } catch (BuildStalledException $e) {
            $this->failStep($logger, $e, $cmd, (string) $tag);
            throw $e;
        } catch (DiskLimitException $e) {
            $this->failStep($logger, $e, $cmd, (string) $tag);
            $this->reclaimStorageAfterDiskLimit($logger);
            throw $e;
        } catch (ProcessSignaledException $e) {
            if (! $logger->isCancelled()) {
                throw $e;
            }
            $process = $e->getProcess();
        } finally {
            $logger->setPid(null);
            $logger->flushBuffers();
        }

        return $process;
    }

    /**
     * @param  list<string>  $tagged
     * @param  ?\Closure(): ?string  $diskFull
     */
    private function stepWatchdog(array $tagged, string $tag, int $idle, string $label, ?\Closure $diskFull): StepWatchdog
    {
        return new StepWatchdog(
            max(0, $idle),
            $label,
            fn (): bool => $this->stepIsBusy($tagged, $tag),
            $diskFull,
            work: fn (): ?int => $this->stepWork($tagged, $tag)
        );
    }

    /**
     * @param  list<string>  $cmd
     */
    private function runLogged(array $cmd, array $env, int $timeout, DeployLogger $logger, ?StepWatchdog $watchdog): Process
    {
        return $this->project->system()->runProcessWithCallbacks(
            $cmd,
            $env,
            $timeout,
            function (Process $process) use ($logger) {
                $logger->setPid($process->getPid());
            },
            function (string $type, string $data) use ($logger) {
                $logger->writeProcessBuffer($type, $data);
            },
            $watchdog
        );
    }

    /**
     * @param  list<string>  $cmd
     */
    private function failStep(DeployLogger $logger, \Throwable $e, array $cmd, string $tag): void
    {
        $logger->flushBuffers();
        $logger->error($e->getMessage());
        $this->stopTaggedStep($cmd, $tag);
    }

    /** Give back what the step took, a half-done pull included. */
    private function reclaimStorageAfterDiskLimit(DeployLogger $logger): void
    {
        try {
            $this->project->innerDocker()->reclaimStorageAfterDiskLimit();
        } catch (\Throwable $reclaim) {
            $logger->warn('Could not reclaim the account\'s Docker storage: '.$reclaim->getMessage());
        }
    }

    /** @return ?\Closure(): ?string */
    private function diskLimitProbe(): ?\Closure
    {
        try {
            $limit = StepDiskLimit::for($this->project);
        } catch (\Throwable) {
            return null;
        }

        return $limit === null ? null : static fn (): ?string => $limit->reason();
    }

    /**
     * @param  list<string>  $cmd
     * @return list<string>
     */
    public function tagStep(array $cmd, string $tag): array
    {
        if ($this->isDindExec($cmd)) {
            return $this->container()->withEnvironment($cmd, self::STEP_ENV, $tag);
        }
        if (self::isHostDockerRun($cmd)) {
            return Privileged::docker()->withRunLabel($cmd, self::STEP_LABEL, $tag);
        }

        return $cmd;
    }

    /**
     * @param  list<string>  $cmd
     */
    private function stopTaggedStep(array $cmd, string $tag): void
    {
        $system = $this->project->system();
        try {
            if ($this->isDindExec($cmd)) {
                $system->runProcess($this->wrap(['sh', '-c', self::KILL_TAGGED_SCRIPT, 'sh', self::STEP_ENV.'='.$tag]), [], 30);
            } elseif (self::isHostDockerRun($cmd)) {
                $ids = self::taggedHostContainerIds($system, $tag);
                if ($ids !== []) {
                    $system->runProcess(Privileged::docker()->forceRemoveContainers(...$ids), [], 60);
                }
            }
        } catch (\Throwable $e) {
            $this->logger()?->warn('Could not stop what the step left running: '.$e->getMessage());
        }
    }

    /**
     * Is a silent step still working, by its container's CPU: the DinD cgroup for a build inside the
     * account (BuildKit is not a child of the exec), `docker stats` of the tagged container for a host build.
     *
     * @param  list<string>  $cmd
     */
    public function stepIsBusy(array $cmd, string $tag): bool
    {
        $system = $this->project->system();
        if ($this->isDindExec($cmd) || RootAccountCompose::isRunRequest($cmd)) {
            $percent = $this->dindCgroupCpuPercent($system);
            if ($percent !== null) {
                return $percent >= self::BUSY_CPU_PERCENT;
            }
            $argv = $this->compose()->cpuPercent(DindEngine::SERVICE);
        } elseif (self::isHostDockerRun($cmd)) {
            $ids = self::taggedHostContainerIds($system, $tag);
            if ($ids === []) {
                return false;
            }
            $argv = Privileged::docker()->cpuPercents(...$ids);
        } else {
            return false;
        }

        return self::cpuPercent($system->exec($argv, [], 30)) >= self::BUSY_CPU_PERCENT;
    }

    private function dindCgroupCpuPercent(System $system): ?float
    {
        try {
            return self::cgroupCpuPercent($system->exec($this->wrap(['sh', '-c', self::CGROUP_CPU_SCRIPT]), [], 30));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Work the step's container has done so far, as one number that only grows: whole CPU seconds
     * plus whole MiB of block and network I/O. Coarse on purpose — a step that has been chowning or
     * unlinking a tree moves it every few seconds, and so does one downloading a large package,
     * while a step that is really hung leaves it alone. Read from the account's cgroup inside dind,
     * so a BuildKit step in a sibling cgroup counts too, or from `docker stats` of the tagged
     * containers for a host build. Null when the step runs somewhere this cannot be read; the CPU
     * probe then decides, as before.
     *
     * @param  list<string>  $cmd
     */
    public function stepWork(array $cmd, string $tag): ?int
    {
        $system = $this->project->system();
        try {
            if ($this->isDindExec($cmd) || RootAccountCompose::isRunRequest($cmd)) {
                return self::cgroupWork($system->exec($this->wrap(['sh', '-c', self::CGROUP_WORK_SCRIPT]), [], 30));
            }
            if (self::isHostDockerRun($cmd)) {
                $ids = self::taggedHostContainerIds($system, $tag);

                return $ids === [] ? null : self::containerWork(
                    $system->exec(Privileged::docker()->workCounters(...$ids), [], 30)
                );
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /** One growing number from "<CPU microseconds> <block I/O bytes>"; null when it cannot be read. */
    public static function cgroupWork(string $reading): ?int
    {
        if (preg_match('/^\s*([0-9]+)\s+([0-9]+)\s*$/', $reading, $m) !== 1) {
            return null;
        }

        return intdiv((int) $m[1], 1_000_000) + intdiv((int) $m[2], 1_048_576);
    }

    /**
     * The same number summed over containers, each a "<CPU microseconds> <bytes>" line; null when
     * a line cannot be read, or when there is none.
     */
    public static function containerWork(string $reading): ?int
    {
        $cpu = 0;
        $io = 0;
        $lines = 0;
        foreach (preg_split('/\R/', trim($reading)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (preg_match('/^\s*([0-9]+)\s+([0-9]+)\s*$/', $line, $m) !== 1) {
                return null;
            }
            $cpu += (int) $m[1];
            $io += (int) $m[2];
            $lines++;
        }

        return $lines === 0 ? null : intdiv($cpu, 1_000_000) + intdiv($io, 1_048_576);
    }

    /** @return list<string> */
    private static function taggedHostContainerIds(System $system, string $tag): array
    {
        $ids = preg_split('/\s+/', trim($system->exec(
            Privileged::docker()->runningContainerIdsWithLabel(self::STEP_LABEL, $tag),
            [],
            30
        ))) ?: [];

        return array_values(array_filter($ids));
    }

    /**
     * CPU percent (100 = one core) from two `<uptime> <usage_usec>` lines of
     * {@see CGROUP_CPU_SCRIPT}; null when they cannot be read.
     */
    public static function cgroupCpuPercent(string $samples): ?float
    {
        if (preg_match_all('/^\s*([0-9]+(?:\.[0-9]+)?)\s+([0-9]+)\s*$/m', $samples, $m) !== 2) {
            return null;
        }
        $elapsed = (float) $m[1][1] - (float) $m[1][0];
        $used = (int) $m[2][1] - (int) $m[2][0];
        if ($elapsed <= 0 || $used < 0) {
            return null;
        }

        return $used / 1_000_000 / $elapsed * 100;
    }

    /** Sum of `docker stats` CPUPerc lines, e.g. "102.15%". */
    public static function cpuPercent(string $stats): float
    {
        preg_match_all('/^\s*([0-9]+(?:\.[0-9]+)?)%\s*$/m', $stats, $m);

        return array_sum(array_map('floatval', $m[1]));
    }

    /** @param list<string> $cmd */
    private function isDindExec(array $cmd): bool
    {
        return $this->container()->isExec($cmd);
    }

    /** @param list<string> $cmd */
    private static function isHostDockerRun(array $cmd): bool
    {
        return Privileged::docker()->isRun($cmd);
    }

    private function compose(): RootCompose
    {
        return Privileged::compose($this->project->composeFilePath());
    }

    private function container(): RootAccountContainer
    {
        return Privileged::accountContainer($this->project->username());
    }

    private function accountCompose(): RootAccountCompose
    {
        return Privileged::accountCompose($this->project->username());
    }

    /**
     * @param  list<string>  $cmd
     */
    public static function stepLabel(array $cmd): string
    {
        if (RootAccountCompose::isRunRequest($cmd)) {
            return 'docker '.implode(' ', RootAccountCompose::commandOf($cmd));
        }
        if (RootAccountContainer::isExecRequest($cmd)) {
            $cmd = RootAccountContainer::commandOf($cmd);
        }
        if (($cmd[0] ?? null) === 'su' && ($c = array_search('-c', $cmd, true)) !== false) {
            return (string) ($cmd[$c + 1] ?? '');
        }
        if (self::isHostDockerRun($cmd)) {
            return 'host build: '.(string) end($cmd);
        }

        return implode(' ', $cmd);
    }
}
