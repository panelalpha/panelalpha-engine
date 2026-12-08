<?php

namespace Tests\Integration\Backup;

use App\Jobs\FillFromStored;
use App\Jobs\RestoreStoredInto;
use App\Lib\Task\FailureCode;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Models\Task;
use App\Support\JobDeadline;
use App\System\Project\Backup\BackupTransfer;
use Tests\Support\InMemoryBackupStore;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * What a restore from a backup store can hit once its task runs, each with a code of its own in the failed task's
 * `details.error_code`, so a client does not read the sentence.
 */
class StoredRestoreFailureCodesTest extends TestCase
{
    use InMemoryBackupStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBackupStore();
        $this->container('target');
    }

    protected function tearDown(): void
    {
        $this->shutBackupStore();
        parent::tearDown();
    }

    public function test_a_template_or_a_backup_written_again_since_the_call_is_not_restored(): void
    {
        $this->store('templates/app', StoredManifestFixture::container());
        $this->store('shop/12', StoredManifestFixture::backup());

        $template = $this->failedRestore(['type' => 'template', 'container' => $this->container->id, 'name' => 'app'], str_repeat('0', 64));
        $backup = $this->failedRestore(['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12], str_repeat('0', 64));
        $fill = $this->failedRestore(['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12], str_repeat('0', 64), FillFromStored::class);

        $this->assertSame('template_changed', $template['error_code']);
        $this->assertSame("Template 'app' changed since this task was queued; it was not restored.", $template['error']);
        $this->assertSame('backup_changed', $backup['error_code']);
        $this->assertSame('backup_changed', $fill['error_code']);
    }

    public function test_a_backup_that_went_or_lost_an_item_since_the_call_names_what_happened(): void
    {
        $document = StoredManifestFixture::backup();
        $sha = hash('sha256', StoredManifestFixture::json($document));
        $this->store('shop/12', $document);
        $source = ['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12];
        unset($this->store->objects['engines/shop/12/files.tar.gz']);

        $lostItem = $this->failedRestore($source, $sha);
        unset($this->store->objects['engines/shop/12/manifest.json']);
        $gone = $this->failedRestore($source, $sha);
        $noTemplate = $this->failedRestore(['type' => 'template', 'container' => $this->container->id, 'name' => 'app'], $sha);
        $noStore = $this->failedRestore([...$source, 'container' => 999], $sha);

        $this->assertSame('backup_items_missing', $lostItem['error_code']);
        $this->assertSame('stored_backup_not_found', $gone['error_code']);
        $this->assertSame('template_not_found', $noTemplate['error_code']);
        $this->assertSame('container_not_found', $noStore['error_code']);
    }

    public function test_an_item_that_does_not_match_its_checksum_is_a_checksum_mismatch(): void
    {
        $this->store->objects['engines/shop/12/files.tar.gz'] = 'tampered';
        $item = new BackupItem;
        $item->id = 1;
        $item->remote_path = 'engines/shop/12/files.tar.gz';
        $item->details = ['type' => 'files', 'name' => 'files', 'sha256' => StoredManifestFixture::SHA];
        $dir = sys_get_temp_dir().'/pa-stored-'.bin2hex(random_bytes(6)).'/';
        mkdir($dir);

        try {
            (new BackupTransfer(new BackupRecord, JobDeadline::startingNow()))->download(collect([$item]), $this->store, $dir);
            $this->fail('A tampered item was taken.');
        } catch (\Throwable $e) {
            $this->assertSame(['Checksum mismatch', 'checksum_mismatch'], [$e->getMessage(), FailureCode::of($e)]);
        } finally {
            array_map(unlink(...), glob($dir.'*') ?: []);
            rmdir($dir);
        }
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  class-string<RestoreStoredInto|FillFromStored>  $job
     * @return array<string, mixed> the failed task's details
     */
    private function failedRestore(array $source, string $sha256, string $job = RestoreStoredInto::class): array
    {
        $task = Task::start(jobType: $job, queue: 'default', username: 'target');
        try {
            (new $job($source, $sha256, 'target'))->attachTask($task)->handle();
            $this->fail('The restore did not fail.');
        } catch (\Throwable) {
            $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        }

        return $task->details ?? [];
    }

    /** @param  array<string, mixed>  $document */
    private function store(string $folder, array $document): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest') {
                $this->store->objects["engines/{$folder}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["engines/{$folder}/manifest.json"] = StoredManifestFixture::json($document);
    }
}
