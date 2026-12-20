<?php

namespace App\System\Project\Dind;

use App\Lib\Backup\ArchivePriority;
use App\Lib\Deploy\Compose\NamedVolumes;
use App\Support\JobBudget;
use App\System\Privileged;
use App\System\Project\Dind as DindProject;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Named-volume archive for backup/restore and for the copies of {@see CopyVolumes} (an alpine container running tar).
 */
final class VolumeArchive
{
    /** The cap a volume archive runs on when the caller passes no timeout. */
    private const COMPOSE_TIMEOUT = JobBudget::COMMAND_SECONDS;

    private const VOLUME_TAR_IMAGE = 'alpine:3.20';

    private const VOLUME_SCRATCH_SUBDIR = '.panelalpha-backup-scratch';

    private const LEFT_RUN_POLL_MICROSECONDS = 500_000;

    public function __construct(
        private DindProject $project,
        private ?int $timeout = null,
    ) {}

    /** The job's step budget when one is passed; one command's cap otherwise. */
    private function timeout(): int
    {
        return $this->timeout ?? self::COMPOSE_TIMEOUT;
    }

    /**
     * @param  array{services?: mixed, volumes?: mixed}  $compose
     * @return list<array{name: string, docker_name: string}>
     */
    public static function volumesFromCompose(array $compose): array
    {
        $services = $compose['services'] ?? [];
        $declared = $compose['volumes'] ?? [];
        if (! is_array($services) || ! is_array($declared)) {
            return [];
        }

        $used = NamedVolumes::usedBy($services, $declared);
        $volumes = [];
        foreach (array_keys($used) as $name) {
            $volumes[] = [
                'name' => $name,
                'docker_name' => self::declaredDockerName($name, $declared[$name] ?? null),
            ];
        }

        return $volumes;
    }

    /** The volume's own `name:` when its declaration sets one, else its compose key. */
    private static function declaredDockerName(int|string $name, mixed $entry): int|string
    {
        if (is_array($entry) && isset($entry['name']) && is_string($entry['name']) && $entry['name'] !== '') {
            return $entry['name'];
        }

        return $name;
    }

    /**
     * @return list<array{name: string, docker_name: string}>
     */
    public function namedVolumes(): array
    {
        $output = $this->project->shell()->execAsUser(
            $this->project->userAppCompose()->config(),
            [],
            120,
        );

        $decoded = json_decode($output, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Failed to parse inner compose config JSON');
        }

        $volumes = self::volumesFromCompose($decoded);
        foreach ($volumes as $index => $volume) {
            $volumes[$index]['docker_name'] = $this->inspectDockerVolumeName($volume['docker_name']);
        }

        return $volumes;
    }

    public function tarVolume(string $dockerName, string $dest): void
    {
        $scratchDir = $this->userPath(self::VOLUME_SCRATCH_SUBDIR);
        $basename = basename($dest);
        $scratchFile = rtrim($scratchDir, '/').'/'.$basename;

        $this->ensureDirectoryOnHost($scratchDir);

        $this->runTarImage(
            [[$dockerName, '/data', 'ro'], [$scratchDir, '/out', 'rw']],
            [...ArchivePriority::configured()->prefix(), 'tar', '-C', '/data', '-czf', '/out/'.$basename, '.'],
        );

        $this->project->system()->exec(Privileged::hostFiles()->moveOverwriting($scratchFile, $dest));
        $this->cleanScratchDir($scratchDir);
    }

    public function ensureVolume(string $dockerName): void
    {
        $this->assertDockerVolumeName($dockerName);

        try {
            $this->project->accountDaemon()->createVolume($dockerName, 120);
        } catch (\Throwable $e) {
            if (! str_contains($e->getMessage(), 'already exists')) {
                throw $e;
            }
        }
    }

    /**
     * A new name for one restore run's work directory in each volume it restores; the run hands the same one to
     * {@see restoreVolume()}, {@see rollbackVolume()} and {@see discardVolumeAside()}.
     */
    public static function newRun(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * The directory a restore run works in inside the volume, named for the run: a directory the app made, or one an
     * earlier run left, is then never taken for this run's own and put back over the live data.
     */
    public static function workDir(string $run): string
    {
        if (preg_match('/^[a-z0-9]{1,32}$/D', $run) !== 1) {
            throw new RuntimeException('Invalid volume restore run');
        }

        return '.panelalpha-restore-'.$run;
    }

    /**
     * Ash-compatible restore-beside script for named volumes, run with the work directory as $1: the archive is
     * unpacked into it, what the volume held moves to its aside/, then the unpacked entries move in. Entries are moved
     * with `--`, as a file name may start with a dash. Anything else in the volume is data, an earlier run's
     * leftover too.
     */
    public static function volumeRestoreScript(): string
    {
        return str_replace("\r", '', <<<'SH'
set -e
cd /data
work="$1"
mkdir -- "$work"
mkdir -- "$work/incoming"
tar -xzf /archive -C "$work/incoming"
mkdir -- "$work/aside"
for entry in * .*; do
  case "$entry" in
    .|..|"$work") continue ;;
  esac
  [ -e "$entry" ] || [ -L "$entry" ] || continue
  mv -- "$entry" "$work/aside/"
done
: > "$work/swapping"
for entry in "$work"/incoming/* "$work"/incoming/.*; do
  case "${entry##*/}" in
    .|..) continue ;;
  esac
  [ -e "$entry" ] || [ -L "$entry" ] || continue
  mv -- "$entry" ./
done
rm -rf -- "$work/incoming"
SH);
    }

    /**
     * Ash-compatible rollback of the run whose work directory is $1; without one the run changed nothing. Only once
     * everything was set aside (`swapping`) do the volume's entries come from the archive and go; before that they
     * are live entries not moved yet, and stay.
     */
    public static function volumeRollbackScript(): string
    {
        return str_replace("\r", '', <<<'SH'
set -e
cd /data
work="$1"
[ -d "$work" ] || exit 0
if [ -d "$work/aside" ]; then
  if [ -e "$work/swapping" ]; then
    mkdir -p -- "$work/failed"
    for entry in * .*; do
      case "$entry" in
        .|..|"$work") continue ;;
      esac
      [ -e "$entry" ] || [ -L "$entry" ] || continue
      mv -- "$entry" "$work/failed/"
    done
  fi
  for entry in "$work"/aside/* "$work"/aside/.*; do
    case "${entry##*/}" in
      .|..) continue ;;
    esac
    [ -e "$entry" ] || [ -L "$entry" ] || continue
    mv -- "$entry" ./
  done
fi
rm -rf -- "$work"
SH);
    }

    /** The scratch copy of the archive goes whether the restore went through or not. */
    public function restoreVolume(string $dockerName, string $archivePath, string $run): void
    {
        $this->assertDockerVolumeName($dockerName);
        $workDir = self::workDir($run);

        $scratchDir = $this->userPath(self::VOLUME_SCRATCH_SUBDIR);
        $basename = basename($archivePath);
        $scratchArchive = rtrim($scratchDir, '/').'/'.$basename;

        $this->ensureDirectoryOnHost($scratchDir);
        try {
            $this->project->system()->exec(Privileged::hostFiles()->copy($archivePath, $scratchArchive));
            $this->runTarImage(
                [[$dockerName, '/data', 'rw'], [$scratchArchive, '/archive', 'ro']],
                [...ArchivePriority::configured()->prefix(), 'sh', '-c', self::volumeRestoreScript(), 'sh', $workDir],
            );
        } finally {
            $this->project->system()->exec(Privileged::hostFiles()->removeIfExists($scratchArchive));
            $this->cleanScratchDir($scratchDir);
        }
    }

    /**
     * Removes the tar containers a dead worker left changing a volume, after $graceSeconds to end: one stopped while it
     * moves a volume's entries aside leaves the rest to be discarded by the rollback.
     */
    public function stopLeftRuns(int $graceSeconds): void
    {
        $daemon = $this->project->accountDaemon();
        $deadline = time() + $graceSeconds;
        while (($running = $daemon->runningOnceIds()) !== [] && time() < $deadline) {
            usleep(self::LEFT_RUN_POLL_MICROSECONDS);
        }
        $daemon->removeContainers($running, force: true);
    }

    /** The archive copies a backup or a restore whose worker died left in the account's home, counted against its disk. */
    public function discardScratch(): void
    {
        $this->cleanScratchDir($this->userPath(self::VOLUME_SCRATCH_SUBDIR));
    }

    /** The volume's data replaced by an archive already in the account's home, as a copy stages it. */
    public function replaceVolume(string $dockerName, string $archiveInHome): void
    {
        $this->assertDockerVolumeName($dockerName);

        $this->runTarImage(
            [[$dockerName, '/data', 'rw'], [$archiveInHome, '/archive', 'ro']],
            ['sh', '-c', self::volumeReplaceScript()],
        );
    }

    /** Ash-compatible: everything in the volume removed, then the archive extracted into it. */
    public static function volumeReplaceScript(): string
    {
        return str_replace("\r", '', <<<'SH'
set -e
cd /data
find . -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
tar -xzf /archive -C /data
SH);
    }

    public function rollbackVolume(string $dockerName, string $run): void
    {
        $this->assertDockerVolumeName($dockerName);

        $this->runTarImage([[$dockerName, '/data', 'rw']], ['sh', '-c', self::volumeRollbackScript(), 'sh', self::workDir($run)]);
    }

    /** What {@see restoreVolume()} set aside, removed once the whole restore went through. */
    public function discardVolumeAside(string $dockerName, string $run): void
    {
        $this->assertDockerVolumeName($dockerName);

        $this->runTarImage([[$dockerName, '/data', 'rw']], ['sh', '-c', self::volumeDiscardAsideScript(), 'sh', self::workDir($run)]);
    }

    /** Ash-compatible: the work directory $1 of the run, with what it set aside, removed. */
    public static function volumeDiscardAsideScript(): string
    {
        return str_replace("\r", '', <<<'SH'
set -e
cd /data
rm -rf -- "$1"
SH);
    }

    /**
     * The tar image run once and removed; like {@see ShellOperations::execAsUser()}, refused once a deploy is
     * cancelled and its output written to a running deploy's log.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $mounts
     * @param  list<string>  $argv
     */
    private function runTarImage(array $mounts, array $argv): void
    {
        $logger = $this->project->shell()->logger();
        $logger?->throwIfCancelled();
        $output = $this->project->accountDaemon()->runOnce(self::VOLUME_TAR_IMAGE, $mounts, $argv, $this->timeout());
        $logger?->writeProcessBuffer(Process::OUT, $output);
        $logger?->flushBuffers();
    }

    private function inspectDockerVolumeName(string $dockerName): string
    {
        $name = $this->project->accountDaemon()->volume($dockerName, 60)['Name'] ?? '';
        if (! is_string($name) || $name === '') {
            throw new RuntimeException('Docker volume inspect returned empty name for: '.$dockerName);
        }

        return $name;
    }

    private function assertDockerVolumeName(string $name): void
    {
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $name)) {
            throw new RuntimeException('Invalid docker volume name');
        }
    }

    private function userPath(string $relative): string
    {
        return rtrim($this->project->homeDirPath(), '/').'/'.ltrim($relative, '/');
    }

    private function ensureDirectoryOnHost(string $path): void
    {
        $this->project->system()->exec(Privileged::hostFiles()->makeDirectories($path));
    }

    private function cleanScratchDir(string $path): void
    {
        if (! $this->pathExistsOnHost($path)) {
            return;
        }

        $this->project->system()->exec(Privileged::hostFiles()->removeTree($path));
    }

    private function pathExistsOnHost(string $path): bool
    {
        return $this->project->system()->runProcess(Privileged::files()->exists($path))->getExitCode() === 0;
    }
}
