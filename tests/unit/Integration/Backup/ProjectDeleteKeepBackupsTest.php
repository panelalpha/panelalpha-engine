<?php

namespace Tests\Integration\Backup;

use App\Exceptions\MysqlUserRefusedException;
use App\Exceptions\ProblemException;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Ftp;
use App\System\Services\Webserver;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\SignInRecordingMysql;
use Tests\TestCase;

/**
 * Project::destroy() with and without `keep_backups`, against a real local store: what is kept stays in the store
 * under the old name, everything else goes as it always has, and a backup that will not go stops the delete before
 * the teardown.
 */
class ProjectDeleteKeepBackupsTest extends TestCase
{
    use InMemoryDatabase;

    private string $store;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $calls;

    private SignInRecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->calls = new \ArrayObject;
        $this->mysql = new SignInRecordingMysql;
        LocalRoot::answerLocally();
        $this->store = sys_get_temp_dir().'/pa-keep-backups-'.bin2hex(random_bytes(4));
        mkdir($this->store, 0777, true);
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        exec('rm -rf '.escapeshellarg($this->store));
        parent::tearDown();
    }

    public function test_keep_backups_keeps_the_completed_ones_in_the_store_and_deletes_the_rest(): void
    {
        $user = $this->makeUser('site', ['mysql_prefix' => 'site_']);
        $this->makeMainDomain($user, 'site.example.test');
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'site_wp']);
        $this->mysql->logins = ['site_wp' => ['plugin' => 'mysql_native_password', 'hash' => '*0D3CED9BEC10A777AEC23CCC353A8C08A633045E']];
        $this->mysql->grants = ['site_wp' => ['site_wp' => 'ALL PRIVILEGES']];
        $completed = $this->backup($user, 'completed');
        $failed = $this->backup($user, 'failed');

        $kept = $this->project($user)->destroy(true);

        $this->assertSame([$completed->id], $kept);
        $this->assertNull(User::find($user->id));
        $this->assertContains('tearDownHosting', $this->calls->getArrayCopy());

        $row = BackupRecord::query()->kept()->find($completed->id);
        $this->assertNotNull($row);
        $this->assertSame('php_hosting', $row->project_kind);
        $this->assertSame('site_', $row->mysql_prefix);
        $this->assertSame('site.example.test', $row->deleted_project['domains'][0]['domain'] ?? null);
        $this->assertSame(['site_wp' => 'ALL PRIVILEGES'], $row->deleted_project['mysql_users'][0]['grants'] ?? null);
        $this->assertSame(['site_wp' => '*0D3CED9BEC10A777AEC23CCC353A8C08A633045E'], $row->mysql_password_hashes);
        $this->assertContains(['deleteUser', 'site_wp'], $this->mysql->recorded(), 'the user is dropped after it was written down');
        $this->assertFileExists($this->objectOf($completed), 'its files stay under the old name');

        $this->assertNull(BackupRecord::query()->find($failed->id));
        $this->assertDirectoryDoesNotExist(dirname($this->objectOf($failed)));
    }

    public function test_without_it_every_backup_goes_as_before(): void
    {
        $user = $this->makeUser('site');
        $completed = $this->backup($user, 'completed');

        $this->assertSame([], $this->project($user)->destroy());

        $this->assertNull(BackupRecord::query()->find($completed->id));
        $this->assertDirectoryDoesNotExist(dirname($this->objectOf($completed)));
        $this->assertSame(0, BackupRecord::query()->kept()->count());
    }

    public function test_a_backup_that_will_not_go_stops_the_delete_before_the_teardown(): void
    {
        $user = $this->makeUser('site');
        $completed = $this->backup($user, 'completed');
        $failed = $this->backup($user, 'failed');
        $this->refuseEveryRootAction();

        try {
            $this->project($user)->destroy(true);
            $this->fail('The delete went ahead.');
        } catch (ProblemException $e) {
            // It was a RuntimeException the API answered as a bare 500.
            $this->assertSame(409, $e->status);
            $this->assertSame('backup_delete_failed', $e->problems[0]['code'] ?? null);
            $this->assertStringContainsString("its backup {$failed->id} in backup container 'disk' could not be deleted: ", $e->problems[0]['message'] ?? '');
            $this->assertStringContainsString('Could not remove backup objects under', $e->problems[0]['message'] ?? '');
        }

        $this->assertNotContains('tearDownHosting', $this->calls->getArrayCopy());
        $this->assertNotNull(User::find($user->id));
        $row = BackupRecord::query()->find($completed->id);
        $this->assertSame($user->id, $row?->user_id, 'the backup to keep is still the project\'s');
        $this->assertNull($row->deleted_project, 'nothing was torn down, so nothing is written down yet');
        $this->assertFileExists($this->objectOf($completed));
    }

    public function test_a_mysql_server_that_cannot_say_how_a_user_signs_in_stops_the_delete_before_anything_goes(): void
    {
        $user = $this->makeUser('site', ['mysql_prefix' => 'site_']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'site_wp']);
        $completed = $this->backup($user, 'completed');
        $failed = $this->backup($user, 'failed');
        $this->mysql->refusal = new MysqlUserRefusedException("Reading how MySQL user 'site_wp' signs in failed: Access denied");

        try {
            $this->project($user)->destroy(true);
            $this->fail('The delete went ahead.');
        } catch (MysqlUserRefusedException $e) {
            $this->assertStringContainsString('Access denied', $e->getMessage());
        }

        $this->assertNotContains('tearDownHosting', $this->calls->getArrayCopy());
        $this->assertSame([], $this->mysql->recorded());
        $this->assertNotNull(User::find($user->id));
        $this->assertNotNull(BackupRecord::query()->find($failed->id), 'not even a backup it would not keep is deleted');
        $this->assertSame($user->id, BackupRecord::query()->find($completed->id)?->user_id);
        $this->assertFileExists($this->objectOf($completed));
    }

    private function backup(User $user, string $status): BackupRecord
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => $this->store, 'credentials' => null],
        );
        $backup = BackupRecord::query()->create([
            'user_id' => $user->id,
            'username' => $user->username,
            'container_id' => $container->id,
            'async_status' => ['backup' => $status],
        ]);
        $path = "{$user->username}/{$backup->id}/home.tar.gz";
        mkdir($this->store.'/'.dirname($path), 0777, true);
        file_put_contents($this->store.'/'.$path, 'archive');
        if ($status === 'completed') {
            BackupItem::query()->create([
                'backup_id' => $backup->id,
                'remote_path' => $path,
                'size_bytes' => 7,
                'details' => ['type' => 'files', 'sha256' => hash('sha256', 'archive')],
            ]);
        }

        return $backup;
    }

    private function objectOf(BackupRecord $backup): string
    {
        return "{$this->store}/{$backup->username}/{$backup->id}/home.tar.gz";
    }

    private function refuseEveryRootAction(): void
    {
        $client = $this->store.'/pa-root';
        file_put_contents($client, "#!/bin/sh\necho 'Operation not permitted' >&2\nexit 1\n");
        chmod($client, 0755);
        LocalRoot::answerWith($client);
    }

    /** The parts that reach the host are recorded instead: the backups, the rows and the store are the point here. */
    private function project(User $user): Project
    {
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('deleteDomainsConfigs', 'deleteDomainsLogsDirs');
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('webserver')->andReturn($webserver);
        $system->shouldReceive('exec')->andReturn('');
        $system->shouldReceive('rebuildDomains');
        $system->shouldReceive('mysql')->andReturn($this->mysql);
        $ftp = Mockery::mock(Ftp::class);
        $ftp->shouldReceive('deleteMany');

        return new class($system, $user, $ftp, $this->calls) extends Project
        {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(System $system, User $user, private Ftp $ftpDouble, private \ArrayObject $calls)
            {
                parent::__construct($system, $user);
            }

            public function tearDownHosting(): void
            {
                $this->calls[] = 'tearDownHosting';
            }

            public function ftp(): Ftp
            {
                return $this->ftpDouble;
            }

            protected function forgetDomainsStatistics(array $domainNames): void {}
        };
    }
}
