<?php

namespace App\System;

use App\System;

/**
 * Switching the engine-hosted panel to another edition image: scripts/panel-edition-switch.sh, started on the host
 * through `at` so it outlives the panel container it replaces, and its run record read back from the host. The
 * record is a directory of one-line files the broker seeds and the script fills in.
 */
class PanelEditionSwitch
{
    public const LOGS_DIR = '/opt/panelalpha/log/panel-edition';

    public const STATUS_IDLE = 'idle';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_FAILED = 'failed';

    /** The script's own state while it puts the previous image back; reported as running. */
    private const STATUS_ROLLING_BACK = 'rolling_back';

    private const UNFINISHED = [self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_ROLLING_BACK];

    private const REPORTED = [self::STATUS_QUEUED, self::STATUS_RUNNING, 'succeeded', self::STATUS_FAILED, 'rolled_back'];

    /** After this a queued run that `at` never started is over. */
    public const QUEUED_GRACE_SECONDS = 300;

    public function __construct(private readonly System $system) {}

    /**
     * The latest run, or `idle` with every other field null when there has never been one.
     *
     * @return array{status: string, edition: ?string, image: ?string, previous_image: ?string, run_id: ?string,
     *   started_at: ?int, finished_at: ?int, reason: ?string}
     */
    public function status(): array
    {
        $dir = self::LOGS_DIR.'/latest';
        $fs = $this->system->filesystem();
        if (! $fs->directoryExists($dir)) {
            return self::record(self::STATUS_IDLE);
        }

        $field = fn (string $name): ?string => self::field($fs->cat("{$dir}/{$name}"));
        $status = $field('status') ?? self::STATUS_QUEUED;
        $reason = $field('reason');
        $finishedAt = self::time($field('finished_at'));

        if (in_array($status, self::UNFINISHED, true) && ! $this->alive($status, $field('queued_at'), $field('pid'))) {
            $reason = $status === self::STATUS_QUEUED
                ? 'the switch never started'
                : 'the switch stopped without finishing; the data snapshot it took is under /opt/panelalpha/backups/panel-edition';
            $status = self::STATUS_FAILED;
            $finishedAt ??= $fs->mtime("{$dir}/status");
        } elseif ($status === self::STATUS_ROLLING_BACK) {
            $status = self::STATUS_RUNNING;
        }

        return self::record(
            in_array($status, self::REPORTED, true) ? $status : self::STATUS_FAILED,
            edition: $field('edition'),
            image: $field('image'),
            previousImage: $field('previous_image'),
            runId: $field('run_id'),
            startedAt: self::time($field('started_at')),
            finishedAt: $finishedAt,
            reason: $reason,
        );
    }

    /** Whether a switch is queued or running now. */
    public function isRunning(): bool
    {
        return in_array($this->status()['status'], [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
    }

    /**
     * Seeds the run as queued and hands the switch to `at` on the host.
     *
     * @return array{status: string, edition: string, image: string, previous_image: string, run_id: string}
     *
     * @throws \RuntimeException when the job could not be queued; the run is then recorded as failed
     */
    public function start(string $project, string $edition, string $imageTag, string $previousImage): array
    {
        $runId = $this->newRunId();
        $process = $this->system->runProcess(Privileged::host()->enqueuePanelEditionSwitch(
            $this->system->engineDirPath(), $runId, $project, $edition, $imageTag, $previousImage,
        ));
        if ($process->getExitCode() !== 0) {
            throw new \RuntimeException(trim('The panel edition switch could not be queued on the host: '
                .($process->getErrorOutput() ?: $process->getOutput())));
        }

        return [
            'status' => self::STATUS_QUEUED,
            'edition' => $edition,
            'image' => PanelEditionImage::reference($edition, $imageTag),
            'previous_image' => $previousImage,
            'run_id' => $runId,
        ];
    }

    protected function newRunId(): string
    {
        return date('Ymd-His').'-'.bin2hex(random_bytes(3));
    }

    private function alive(string $status, ?string $queuedAt, ?string $pid): bool
    {
        if ($status === self::STATUS_QUEUED) {
            return $queuedAt !== null && ctype_digit($queuedAt) && time() - (int) $queuedAt < self::QUEUED_GRACE_SECONDS;
        }

        return $pid !== null && ctype_digit($pid) && (int) $pid > 1
            && $this->system->runProcess(Privileged::host()->processExists((int) $pid))->getExitCode() === 0;
    }

    /**
     * @return array{status: string, edition: ?string, image: ?string, previous_image: ?string, run_id: ?string,
     *   started_at: ?int, finished_at: ?int, reason: ?string}
     */
    private static function record(
        string $status,
        ?string $edition = null,
        ?string $image = null,
        ?string $previousImage = null,
        ?string $runId = null,
        ?int $startedAt = null,
        ?int $finishedAt = null,
        ?string $reason = null,
    ): array {
        return [
            'status' => $status,
            'edition' => $edition,
            'image' => $image,
            'previous_image' => $previousImage,
            'run_id' => $runId,
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'reason' => $reason,
        ];
    }

    private static function field(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function time(?string $value): ?int
    {
        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }
}
