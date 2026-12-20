<?php

namespace App\System\Project\Backup;

use App\Support\JobBudget;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use App\System\Project\Dind\VolumeArchive;

/** The named volumes of a DinD account's inner stack. */
class ProjectVolumes
{
    /** Long enough for a tar container to finish moving entries aside, short enough for the minutely task sweep. */
    private const LEFT_RUN_GRACE_SECONDS = 30;

    public function __construct(
        private UserProject $project,
        private JobDeadline $deadline,
    ) {}

    /**
     * @return list<array{name: string, docker_name: string}>
     */
    public function names(): array
    {
        return $this->archiver($this->deadline->stepSeconds())->namedVolumes();
    }

    public function archive(string $dockerName, string $dest): void
    {
        $this->archiver($this->deadline->stepSeconds())->tarVolume($dockerName, $dest);
    }

    public function ensure(string $dockerName): void
    {
        $this->archiver($this->deadline->stepSeconds())->ensureVolume($dockerName);
    }

    /** $run names the restore run ({@see VolumeArchive::newRun()}); its rollback and discard take the same one. */
    public function restore(string $dockerName, string $archivePath, string $run): void
    {
        $this->archiver($this->deadline->stepSeconds())->restoreVolume($dockerName, $archivePath, $run);
    }

    public function rollback(string $dockerName, string $run): void
    {
        $this->archiver(JobBudget::CLEANUP_SECONDS)->rollbackVolume($dockerName, $run);
    }

    /** What {@see restore()} set aside, once every item of the restore is back. */
    public function discardAside(string $dockerName, string $run): void
    {
        $this->archiver(JobBudget::CLEANUP_SECONDS)->discardVolumeAside($dockerName, $run);
    }

    /** Before what a dead run left is cleaned up or put back, so none of its tar containers changes it afterwards. */
    public function stopLeftRuns(): void
    {
        $this->archiver(JobBudget::CLEANUP_SECONDS)->stopLeftRuns(self::LEFT_RUN_GRACE_SECONDS);
    }

    public function discardScratch(): void
    {
        $this->archiver(JobBudget::CLEANUP_SECONDS)->discardScratch();
    }

    private function archiver(int $timeout): VolumeArchive
    {
        return new VolumeArchive(DindRuntime::of($this->project), $timeout);
    }
}
