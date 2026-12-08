<?php

namespace App\System\Project\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\Template\TemplateLocation;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\Backup as BackupRecord;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use App\System\Project\Backup\Manifest\BackupManifest;
use Throwable;

/**
 * Everything a backup captures of a project, uploaded into a template's folder with the manifest last. No backup row is
 * written: the run reads a {@see BackupRecord} that is never saved, and the items it uploaded are listed in the manifest
 * alone, so nothing of this engine ties the template to the project.
 */
class TemplateCapture
{
    public const string KIND = 'template';

    /** @var list<string> the keys stored so far, which a failure removes again */
    private array $stored = [];

    /** @var list<array<string, mixed>> the items as the manifest lists them */
    private array $items = [];

    private int $sizeBytes = 0;

    public function __construct(
        private UserProject $project,
        private TemplateLocation $location,
        private JobDeadline $deadline,
    ) {}

    /**
     * Under the deploy lock as a backup is; a container's stack is stopped while its files, volumes and databases are
     * captured, and started again before the upload. A failure removes what this run uploaded.
     *
     * @return int the bytes stored; the manifest is read from the store, never handed back
     */
    public function run(BackupStorage $storage): int
    {
        $record = $this->record();
        $lock = DeployLock::acquireFor($this->project->username(), DeployLock::HOLDER_BACKUP);

        try {
            $capture = new BackupCapture($this->project, $record, $this->deadline, $this->content());
            $this->project->system()->filesystem()->assertFreeSpace($capture->requiredBytes());
            $this->project->runsInDind()
                ? $this->captureContainer($capture, $record, $storage)
                : $this->captureClassic($capture, $record, $storage);
        } catch (Throwable $e) {
            $this->discard($storage, $e);
        } finally {
            $lock->release();
        }

        return $this->sizeBytes;
    }

    /** The staging directory's name for this run, beside the project's backups' numbered ones. */
    public function stagingId(): string
    {
        return self::KIND.'-'.$this->location->name;
    }

    protected function content(): ProjectContent
    {
        return ProjectContent::of($this->project, $this->deadline);
    }

    protected function stack(): AppStack
    {
        return new AppStack($this->project);
    }

    /** @param  list<array<string, mixed>>  $items */
    protected function manifest(BackupRecord $record, array $items): BackupManifest
    {
        return BackupManifest::of($this->project, $record, $items);
    }

    private function captureContainer(BackupCapture $capture, BackupRecord $record, BackupStorage $storage): void
    {
        $stack = new StoppedStack($this->project, $this->stack(), new StagingDirectory($this->project));
        $stack->run($this->stagingId(), function (string $stagingDir) use ($capture, $record, $storage, $stack): void {
            $capture->write($stagingDir);
            $stack->tryStart($this->stagingId());
            $this->upload($capture, $record, $storage, $stagingDir);
        });
    }

    private function captureClassic(BackupCapture $capture, BackupRecord $record, BackupStorage $storage): void
    {
        $staging = new StagingDirectory($this->project);
        $stagingDir = $staging->path($this->project->username(), $this->stagingId());
        $staging->ensure($stagingDir);

        try {
            $capture->write($stagingDir);
            $this->upload($capture, $record, $storage, $stagingDir);
        } finally {
            $staging->clean($stagingDir);
        }
    }

    /** The items first, then the manifest that lists them; one that could not describe the whole project is not uploaded. */
    private function upload(BackupCapture $capture, BackupRecord $record, BackupStorage $storage, string $stagingDir): void
    {
        $transfer = new BackupTransfer($record, $this->deadline);
        $transfer->uploadUnder($storage, $this->location->prefix(), $capture->manifest($stagingDir), $this->uploaded(...));

        $manifest = $this->manifest($record, $this->items);
        $document = $manifest->document();
        self::assertComplete($document);
        $transfer->uploadUnder($storage, $this->location->prefix(), [$manifest->write($stagingDir, $document)], $this->uploaded(...));
    }

    /** @param  array<string, string>  $details */
    private function uploaded(string $key, int $sizeBytes, array $details): void
    {
        $this->stored[] = $key;
        $this->sizeBytes += $sizeBytes;
        if (($details['type'] ?? null) !== BackupManifest::TYPE) {
            $this->items[] = ['file' => basename($key), 'size_bytes' => $sizeBytes, ...$details];
        }
    }

    /** @param  array<string, mixed>  $document */
    private static function assertComplete(array $document): void
    {
        $incomplete = $document['incomplete'] ?? [];
        if ($incomplete === []) {
            return;
        }
        $parts = array_map(
            static fn (mixed $part): string => is_array($part) ? ($part['section'] ?? '?').': '.($part['error'] ?? '') : '?',
            is_array($incomplete) ? $incomplete : [],
        );

        throw new \RuntimeException('The template could not describe every part of the project, so it was not kept: '.implode('; ', $parts));
    }

    /** A backup row that is never saved: what the capture and the manifest read of a backup. */
    private function record(): BackupRecord
    {
        $record = new BackupRecord;
        $record->user_id = $this->project->model()->id;
        $record->username = $this->project->username();
        $record->kind = self::KIND;
        $record->note = null;
        $record->contents = ['files' => true, 'databases' => true];
        $record->created_at = now();

        return $record;
    }

    /**
     * Only the keys this run stored: another engine may be writing the same name. The emptied folder goes too.
     *
     * @throws \RuntimeException with the reason the capture failed
     */
    private function discard(BackupStorage $storage, Throwable $e): never
    {
        $cleanup = null;
        try {
            foreach ($this->stored as $key) {
                $storage->delete($key);
            }
            if ($storage->listFiles($this->location->prefix()) === []) {
                $storage->deletePrefix($this->location->prefix());
            }
        } catch (Throwable $failure) {
            $cleanup = $failure->getMessage();
        }

        throw new \RuntimeException($cleanup === null ? $e->getMessage() : $e->getMessage().'; cleanup failed: '.$cleanup, 0, $e);
    }
}
