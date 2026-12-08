<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Stored\StoredBackups;
use App\Models\BackupContainer;
use Illuminate\Support\Facades\Artisan;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/** pae backup:stored:list, :show, :restore-into and :fill against a store held in memory. */
class StoredBackupCommandsTest extends TestCase
{
    use InMemoryDatabase;

    private FakeStorage $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        LocalRoot::answerLocally();
        $this->store = new FakeStorage;
        $this->app->instance(StoredBackups::class, new StoredBackups(fn (): FakeStorage => $this->store));
        BackupContainer::query()->create(['name' => 'shared', 'driver' => 'local', 'location' => '/srv/backups', 'credentials' => null])->makeDefault();
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_list_reads_the_store_and_takes_one_project(): void
    {
        $this->artisan('backup:stored:list')->expectsOutputToContain('No project backups with a manifest in this store.')->assertExitCode(0);
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->storeBackup('blog', 3, StoredManifestFixture::backup(['project' => ['username' => 'blog'], 'backup' => ['id' => 3]], StoredManifestFixture::wordPress()));
        $this->store->objects['old/4/home.tar.gz'] = 'x';

        $this->assertSame(0, Artisan::call('backup:stored:list', ['--json' => true]));
        $this->assertSame([['blog', 3], ['shop', 12]], array_map(static fn (array $row): array => [$row['project'], $row['backup']], json_decode(Artisan::output(), true)));
        $this->assertSame(0, Artisan::call('backup:stored:list', ['--project' => 'shop', '--container' => 'shared']));
        $this->assertStringContainsString('files + databases', Artisan::output());
        $this->artisan('backup:stored:list --project=../x')->expectsOutputToContain('project is not a project name.')->assertExitCode(1);
    }

    public function test_show_reads_one_backup_and_says_whether_it_can_be_restored(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup([], StoredManifestFixture::wordPress()));
        unset($this->store->objects['shop/12/database-shop_extra.sql.gz']);

        $this->artisan('backup:stored:show shop 12')
            ->expectsOutputToContain("Backup:      Backup 12 of 'shop'")
            ->expectsOutputToContain('Runtime:     php_hosting')
            ->expectsOutputToContain('WordPress:   6.8.1')
            ->expectsOutputToContain('Missing:     database-shop_extra.sql.gz')
            ->expectsOutputToContain('Restorable:  no: ')
            ->assertExitCode(0);
        $this->artisan('backup:stored:show old 4')->expectsOutputToContain("No backup 4 of 'old' with a manifest.json in this store.")->assertExitCode(1);
        $this->artisan('backup:stored:show shop latest')->expectsOutputToContain("No backup 'latest' of 'shop' with a manifest.json in this store.")->assertExitCode(1);
    }

    public function test_restore_into_refuses_a_backup_no_project_can_be_made_from(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        unset($this->store->objects['shop/12/files.tar.gz']);

        $this->artisan('backup:stored:restore-into shop 12 --as=copy --force')
            ->expectsOutputToContain("Backup 12 of 'shop' lacks items its manifest lists, or holds them at another size: files.tar.gz.")
            ->assertExitCode(1);
        $this->artisan('backup:stored:restore-into shop 99 --force')
            ->expectsOutputToContain("No backup 99 of 'shop' with a manifest.json in this store.")
            ->assertExitCode(1);
    }

    public function test_fill_needs_an_existing_project_of_the_backups_kind(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $blog = $this->makeUser('blog', ['mysql_prefix' => 'blog_']);

        $this->artisan('backup:stored:fill shop 12 --force')->expectsOutputToContain('Pass the project to fill with --into: none was named.')->assertExitCode(1);
        $this->artisan('backup:stored:fill shop 12 --into=nobody --force')->expectsOutputToContain('that project was not found.')->assertExitCode(1);
        $this->artisan('backup:stored:fill shop 99 --into=blog --force')->expectsOutputToContain("No backup 99 of 'shop' with a manifest.json in this store.")->assertExitCode(1);
        $this->artisan('backup:stored:fill shop 12 --into=blog --force')
            ->expectsOutputToContain("Backup 12 of 'shop' is a container project and 'blog' is a php_hosting one")
            ->assertExitCode(1);
        $this->assertNull($blog->refresh()->getDetails()['source'] ?? null);
    }

    /** @param  array<string, mixed>  $document */
    private function storeBackup(string $project, int $id, array $document): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest') {
                $this->store->objects["{$project}/{$id}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["{$project}/{$id}/manifest.json"] = StoredManifestFixture::json($document);
    }
}
