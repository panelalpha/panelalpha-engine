<?php

namespace Tests\Integration\Backup;

use App\Exceptions\NotFoundException;
use App\Jobs\RestoreBackupInto;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\KeptBackupSource;
use App\Lib\Project\Restore\RestoreSource;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\KeptBackupFixture;
use Tests\Support\SignInRecordingMysql;
use Tests\TestCase;

/** `pae backup:kept:restore-into`, and the queued restore of a kept backup reading the deleted project from its record. */
class KeptBackupRestoreIntoCommandTest extends TestCase
{
    use InMemoryDatabase;
    use KeptBackupFixture;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->bootInMemoryDatabase();
        Queue::fake();
    }

    public function test_it_restores_a_kept_backup_into_the_named_project(): void
    {
        $backup = $this->keptShop();
        $restore = $this->fakeRestore();
        app()->instance(ProjectRestore::class, $restore);

        $this->artisan('backup:kept:restore-into', [
            'backup' => (string) $backup->id,
            '--as' => 'bob',
            '--domain' => 'bob.example.test',
            '--memory-limit' => '512',
            '--force' => true,
        ])->expectsOutput("Backup {$backup->id} restored into project 'bob' (bob.example.test).")
            ->assertExitCode(0);

        $this->assertCount(1, $restore->calls);
        $this->assertSame($backup->id, $restore->calls[0]['backup']);
        $this->assertInstanceOf(KeptBackupSource::class, $restore->calls[0]['source']);
        $this->assertSame('shop', $restore->calls[0]['source']->username());
        $this->assertSame('dind', $restore->calls[0]['params']['template'], 'the new project is of the deleted project\'s kind');
        $this->assertSame('512', $restore->calls[0]['params']['memory_limit']);
    }

    public function test_a_failed_restore_is_reported(): void
    {
        $backup = $this->keptShop();
        app()->instance(ProjectRestore::class, $this->fakeRestore(new RuntimeException('restore blew up')));

        $this->artisan('backup:kept:restore-into', ['backup' => (string) $backup->id, '--as' => 'bob', '--force' => true])
            ->expectsOutput('restore blew up')
            ->assertExitCode(1);
    }

    public function test_it_needs_the_new_name_and_asks_before_it_restores(): void
    {
        $backup = $this->keptShop();
        $restore = $this->fakeRestore();
        app()->instance(ProjectRestore::class, $restore);

        $this->artisan('backup:kept:restore-into', ['backup' => (string) $backup->id])
            ->expectsOutput('Pass the new project name with --as.')
            ->assertExitCode(1);
        $this->artisan("backup:kept:restore-into --no-interaction {$backup->id} --as=bob")
            ->expectsOutputToContain('pass --force')
            ->assertExitCode(1);

        $this->assertSame([], $restore->calls);
    }

    public function test_a_backup_that_still_has_its_project_is_not_found(): void
    {
        $attached = $this->completedBackupOf($this->makeUser('live', ['template' => 'dind', 'mysql_prefix' => 'live_']));

        try {
            Artisan::call('backup:kept:restore-into', ['backup' => (string) $attached->id, '--as' => 'bob', '--force' => true]);
            $this->fail('A backup that still has its project was restored as a kept one.');
        } catch (NotFoundException $e) {
            $this->assertSame("Kept backup '{$attached->id}' not found.", $e->getMessage());
        }
    }

    /** The task restores a kept backup from what it recorded; the project it was taken of is gone. */
    public function test_the_queued_restore_reads_a_kept_backup_from_its_record(): void
    {
        $backup = $this->keptShop();
        $this->makeUser('bob', ['template' => 'dind', 'mysql_prefix' => 'bob_']);
        $restore = $this->fakeRestore();
        app()->instance(ProjectRestore::class, $restore);

        (new RestoreBackupInto($backup->id, 'bob'))->handle();

        $this->assertCount(1, $restore->restored);
        $this->assertInstanceOf(KeptBackupSource::class, $restore->restored[0]['source']);
        $this->assertSame('shop', $restore->restored[0]['source']->username());
        $this->assertSame('bob', $restore->restored[0]['target']);
    }

    private function keptShop(): BackupRecord
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');

        return $this->keptBackupOf($user, new SignInRecordingMysql);
    }

    private function fakeRestore(?RuntimeException $failure = null): KeptFakeRestore
    {
        return new KeptFakeRestore($failure);
    }
}

/** Records what a restore was asked to do, and does none of it. */
class KeptFakeRestore extends ProjectRestore
{
    /** @var list<array{backup: int, source: RestoreSource, params: array<string, mixed>}> */
    public array $calls = [];

    /** @var list<array{source: RestoreSource, target: string}> */
    public array $restored = [];

    public function __construct(private readonly ?RuntimeException $failure = null) {}

    public function restoreNowFrom(RestoreSource $source, BackupRecord $record, NewProjectInput $input): User
    {
        $this->calls[] = ['backup' => $record->id, 'source' => $source, 'params' => $input->params];
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return new User(['username' => $input->params['username'], 'domain' => $input->params['domain'] ?? null]);
    }

    public function restoreFrom(RestoreSource $source, BackupRecord $record, User $target, ?callable $log = null): void
    {
        $this->restored[] = ['source' => $source, 'target' => $target->username];
    }
}
