<?php

namespace Tests\Integration\Backup;

use App\Jobs\FillFromStored;
use App\Jobs\RestoreStoredInto;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Host\ApiFeatures;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryBackupStore;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * The backups projects filed in a store held in memory, as another engine wrote them: they are listed and read by their
 * manifests, and a project is made or filled from one, with every refusal answered before a task is queued and nothing
 * written to the store or to a backup row.
 */
class StoredBackupHttpTest extends TestCase
{
    use InMemoryBackupStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBackupStore();
    }

    protected function tearDown(): void
    {
        $this->shutBackupStore();
        parent::tearDown();
    }

    public function test_the_list_reads_every_backup_with_a_manifest_and_nothing_else(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->storeBackup('shop', 7, StoredManifestFixture::backup(['backup' => ['id' => 7, 'kind' => 'scheduled', 'contents' => ['files' => false, 'databases' => true]]]));
        $this->storeBackup('blog', 3, StoredManifestFixture::backup(['project' => ['username' => 'blog'], 'backup' => ['id' => 3]], StoredManifestFixture::wordPress()));
        $this->store->objects['engines/old/4/files.tar.gz'] = 'written before manifests';
        $this->store->objects['engines/templates/wp-shop/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container());
        $this->store->objects['engines/shop/latest/manifest.json'] = '{}';
        $this->store->objects['other-prefix/shop/9/manifest.json'] = '{}';

        $response = $this->getJson("/api/backup-containers/{$this->container->id}/stored-backups");

        $response->assertOk();
        $this->assertSame([['blog', 3], ['shop', 7], ['shop', 12]], array_map(static fn (array $row): array => [$row['project'], $row['backup']], $response->json('data')));
        $this->assertSame([
            'project' => 'shop', 'backup' => 12, 'created_at' => '2026-11-30T12:00:00Z', 'kind' => 'manual',
            'contents' => ['files' => true, 'databases' => true], 'size_bytes' => $this->folderSize('shop/12'), 'runtime' => 'container', 'encryption' => null,
        ], $response->json('data.2'));
        $response->assertJsonPath('data.0.runtime', 'php_hosting');
        $response->assertJsonPath('data.1.kind', 'scheduled');
        $response->assertJsonPath('data.1.contents', ['files' => false, 'databases' => true]);
    }

    public function test_the_list_takes_one_project_and_shows_a_manifest_it_does_not_take_with_its_error(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->storeBackup('blog', 3, StoredManifestFixture::backup(['project' => ['username' => 'blog'], 'backup' => ['id' => 3]]));
        $this->store->objects['engines/shop/13/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::backup(['schema_version' => 3, 'backup' => ['id' => 13]]));
        $this->store->objects['engines/shop/14/manifest.json'] = 'not json';

        $response = $this->getJson('/api/backup-containers/shared/stored-backups?project=shop');

        $response->assertOk();
        $this->assertSame([12, 13, 14], array_column($response->json('data'), 'backup'));
        $this->assertSame(['manifest_schema_unsupported', 'manifest_invalid'], [$response->json('data.1.error'), $response->json('data.2.error')]);
        $this->assertNull($response->json('data.1.kind'));
        $this->assertSame([], $this->getJson('/api/backup-containers/shared/stored-backups?project=nobody')->json('data'));
        $this->assertProblem($this->getJson('/api/backup-containers/shared/stored-backups?project=../shop'), 422, 'project', 'project_name_invalid');
        $this->getJson('/api/backup-containers/999/stored-backups')->assertNotFound();
    }

    public function test_a_store_without_a_prefix_is_listed_from_its_root(): void
    {
        $this->container->update(['credentials' => null]);
        $this->store->objects['shop/12/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::backup());
        $this->store->objects['templates/wp/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container());

        $response = $this->getJson('/api/backup-containers/shared/stored-backups');

        $this->assertSame([['shop', 12]], array_map(static fn (array $row): array => [$row['project'], $row['backup']], $response->json('data')));
    }

    public function test_a_backup_reads_back_with_what_its_folder_holds_and_whether_it_can_be_restored(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $before = $this->store->objects;

        $response = $this->getJson("/api/backup-containers/{$this->container->id}/stored-backups/shop/12");

        $response->assertOk();
        $response->assertJsonPath('data.project', 'shop');
        $response->assertJsonPath('data.backup', 12);
        $response->assertJsonPath('data.container_id', $this->container->id);
        $response->assertJsonPath('data.kind', 'manual');
        $response->assertJsonPath('data.runtime', 'container');
        $response->assertJsonPath('data.manifest.mysql.prefix', 'shop_');
        $response->assertJsonPath('data.missing', []);
        $response->assertJsonPath('data.restorable', true);
        $response->assertJsonPath('data.refusal', null);
        $this->assertCount(5, $response->json('data.items_present'));
        $this->assertSame($before, $this->store->objects);
        $this->assertSame([], array_filter($this->store->calls, static fn (string $call): bool => $call === 'put'));
    }

    public function test_an_inspect_says_why_a_backup_cannot_be_restored(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup(), skip: ['volume-db_data.tar.gz']);
        $this->storeBackup('shop', 13, StoredManifestFixture::backup([
            'backup' => ['id' => 13, 'contents' => ['files' => false, 'databases' => true]],
            'items' => [StoredManifestFixture::item('database-shop_app.sql.gz', 'database', 'shop_app', 20)],
        ]));
        $this->storeBackup('shop', 14, StoredManifestFixture::backup(['backup' => ['id' => 14], 'incomplete' => [['section' => 'wordpress', 'error' => 'wp-cli failed']]]));
        $this->storeBackup('shop', 15, StoredManifestFixture::backup(['backup' => ['id' => 15], 'incomplete' => [['section' => 'cron', 'error' => 'unreadable']]]));

        $codes = [];
        foreach ([12, 13, 14, 15] as $id) {
            $response = $this->getJson("/api/backup-containers/shared/stored-backups/shop/{$id}");
            $response->assertOk();
            $codes[$id] = [$response->json('data.restorable'), $response->json('data.refusal.code')];
        }

        $this->assertSame([
            12 => [false, 'backup_items_missing'],
            13 => [false, 'backup_not_whole'],
            14 => [false, 'manifest_incomplete'],
            15 => [true, null],
        ], $codes);
        $this->getJson('/api/backup-containers/shared/stored-backups/shop/12')->assertJsonPath('data.missing', ['volume-db_data.tar.gz']);
    }

    public function test_a_folder_without_a_manifest_or_a_name_that_is_not_one_is_not_found(): void
    {
        $this->store->objects['engines/old/4/files.tar.gz'] = 'written before manifests';
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $base = "/api/backup-containers/{$this->container->id}/stored-backups";

        $this->assertProblem($this->getJson("{$base}/old/4"), 404, 'backup', 'stored_backup_not_found');
        $this->assertProblem($this->getJson("{$base}/shop/99"), 404, 'backup', 'stored_backup_not_found');
        $this->assertProblem($this->getJson("{$base}/shop/012"), 404, 'backup', 'stored_backup_not_found');
        $this->assertProblem($this->getJson("{$base}/shop/latest"), 404, 'backup', 'stored_backup_not_found');
        $this->assertProblem($this->getJson("{$base}/Shop..x/12"), 404, 'backup', 'stored_backup_not_found');
        $this->assertProblem($this->getJson("{$base}/templates/12"), 404, 'backup', 'stored_backup_not_found');
        $this->getJson('/api/backup-containers/999/stored-backups/shop/12')->assertNotFound();
        $this->assertSame([], array_filter($this->store->calls, static fn (string $call): bool => str_contains($call, '..')));
    }

    public function test_a_manifest_of_another_backup_or_schema_is_refused(): void
    {
        $this->store->objects['engines/shop/20/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::backup());
        $this->store->objects['engines/blog/12/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::backup());
        $this->store->objects['engines/shop/21/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container());
        $this->store->objects['engines/shop/22/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::backup(['schema_version' => 3, 'backup' => ['id' => 22]]));
        $base = "/api/backup-containers/{$this->container->id}/stored-backups";

        $this->assertProblem($this->getJson("{$base}/shop/20"), 422, 'backup', 'manifest_invalid');
        $this->assertProblem($this->getJson("{$base}/blog/12"), 422, 'backup', 'manifest_invalid');
        $this->assertProblem($this->getJson("{$base}/shop/21"), 422, 'backup', 'manifest_invalid');
        $this->assertProblem($this->getJson("{$base}/shop/22"), 422, 'backup', 'manifest_schema_unsupported');
    }

    public function test_a_store_that_cannot_be_read_is_a_502(): void
    {
        $this->app->instance(StoredBackups::class, new StoredBackups(fn () => throw new \RuntimeException('connection refused')));

        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/stored-backups"), 502, 'container', 'store_unreachable');
        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/stored-backups/shop/12"), 502, 'container', 'store_unreachable');
    }

    public function test_a_new_project_is_made_from_another_engines_backup_under_a_new_name(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());

        $response = $this->create('copyproj', ['container' => (string) $this->container->id, 'project' => 'shop', 'backup' => '12']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('dind', $target->getTemplate());
        $this->assertSame('pending', $target->asyncStatus()['restore']);
        $this->assertSame('compose', $target->getDeployStrategy());
        $this->assertSame(['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12], $target->getDetails()['source']);
        $this->assertNotSame('suspended', $target->status, 'the backup was taken of a suspended project');
        $task = Task::query()->findOrFail((int) $response->json('data.id'));
        $this->assertSame('copyproj', $task->username);
        $this->assertSame(['create_from_backup', 'backup', 'shop', 12, 'copyproj', 'copyproj.test'], [
            $task->details['action'], $task->details['source_type'], $task->details['project'], $task->details['backup'], $task->details['target'], $task->details['domain'],
        ]);
        Queue::assertPushed(RestoreStoredInto::class, fn (RestoreStoredInto $job): bool => $job->targetUsername === 'copyproj'
            && $job->source === ['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12] && $job->admin === null);
        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_a_lost_server_is_rebuilt_under_the_same_name_and_a_wordpress_takes_no_administrator(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup([], StoredManifestFixture::wordPress()));
        $source = ['container' => 'shared', 'project' => 'shop', 'backup' => 12];

        $refused = $this->create('shop', [...$source, 'wordpress' => ['admin_user' => 'a', 'admin_email' => 'a@example.test', 'admin_password' => 'long enough']]);
        $response = $this->create('shop', $source);

        $this->assertProblem($refused, 422, 'source.wordpress', 'unknown_field');
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNotSame('dind', User::findByUsername('shop')?->getTemplate(), 'a PHP hosting backup makes a PHP hosting project');
        Queue::assertPushed(RestoreStoredInto::class, static fn (RestoreStoredInto $job): bool => $job->targetUsername === 'shop' && $job->admin === null);
    }

    public function test_a_backup_this_engine_wrote_is_restored_without_its_row_being_touched(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $own = new BackupRecord(['username' => 'shop', 'container_id' => $this->container->id, 'kind' => 'manual', 'contents' => ['files' => true, 'databases' => true]]);
        $own->id = 12;
        $own->setBackupStatus('completed');
        $own->save();
        $row = $own->fresh()?->getAttributes();

        $response = $this->create('copyproj', ['container' => 'shared', 'project' => 'shop', 'backup' => 12]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($row, BackupRecord::query()->findOrFail(12)->getAttributes());
        $this->assertSame(1, BackupRecord::query()->count());
        $this->assertSame(0, BackupItem::query()->count());
    }

    public function test_the_backup_source_is_checked_before_anything_is_created(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->storeBackup('shop', 13, StoredManifestFixture::backup(['backup' => ['id' => 13]]), skip: ['files.tar.gz']);
        $this->storeBackup('shop', 14, StoredManifestFixture::backup([
            'backup' => ['id' => 14, 'contents' => ['files' => true, 'databases' => false]],
            'items' => [StoredManifestFixture::item('files.tar.gz', 'files', 'files', 100)],
        ]));
        $this->storeBackup('shop', 15, StoredManifestFixture::backup(['backup' => ['id' => 15], 'incomplete' => [['section' => 'mysql', 'error' => 'gone away']]]));
        $this->store->objects['engines/shop/16/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::backup(['schema_version' => 3, 'backup' => ['id' => 16]]));
        $this->store->objects['engines/old/4/files.tar.gz'] = 'written before manifests';
        $source = fn (array $changes): array => ['container' => 'shared', 'project' => 'shop', 'backup' => '12', ...$changes];

        $this->assertProblem($this->create('copyproj', $source(['backup' => '99'])), 422, 'source.backup', 'stored_backup_not_found');
        $this->assertProblem($this->create('copyproj', $source(['project' => 'old', 'backup' => '4'])), 422, 'source.backup', 'stored_backup_not_found');
        $this->assertProblem($this->create('copyproj', $source(['container' => 'nowhere'])), 422, 'source.container', 'container_not_found');
        $this->assertProblem($this->create('copyproj', $source(['backup' => '../12'])), 422, 'source.backup', 'source_backup_invalid');
        $this->assertProblem($this->create('copyproj', $source(['project' => 'shop/../blog'])), 422, 'source.backup', 'source_backup_invalid');
        $this->assertProblem($this->create('copyproj', $source(['project' => null])), 422, 'source.project', 'source_project_required');
        $this->assertProblem($this->create('copyproj', $source(['backup' => null])), 422, 'source.backup', 'source_backup_required');
        $this->assertProblem($this->create('copyproj', $source(['backup' => '13'])), 422, 'source.backup', 'backup_items_missing');
        $this->assertProblem($this->create('copyproj', $source(['backup' => '14'])), 422, 'source.backup', 'backup_not_whole');
        $this->assertProblem($this->create('copyproj', $source(['backup' => '15'])), 422, 'source.backup', 'manifest_incomplete');
        $this->assertProblem($this->create('copyproj', $source(['backup' => '16'])), 422, 'source.backup', 'manifest_schema_unsupported');
        $this->assertProblem($this->create('copyproj', $source([]), ['runtime' => 'container']), 422, 'runtime', 'field_not_allowed');
        $this->assertProblem($this->create('copyproj', $source([]), ['build' => ['env_vars' => ['A' => 'b']]]), 422, 'build', 'field_not_allowed');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_database_name_the_server_already_has_is_a_409(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->mysql->existingDatabases = ['shop_extra'];

        $response = $this->create('shop', ['container' => 'shared', 'project' => 'shop', 'backup' => 12]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'database_exists');
        $this->assertNull(User::findByUsername('shop'));
    }

    public function test_an_empty_project_is_filled_from_a_backup_of_its_kind(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->container('app1');

        $response = $this->fill('app1', ['container' => 'shared', 'project' => 'shop', 'backup' => 12]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.details.action', 'fill_from_backup');
        $this->assertSame(['type' => 'backup', 'container' => $this->container->id, 'project' => 'shop', 'backup' => 12], User::findByUsername('app1')?->getDetails()['source']);
        Queue::assertPushed(FillFromStored::class, static fn (FillFromStored $job): bool => $job->targetUsername === 'app1'
            && $job->source['project'] === 'shop' && $job->source['backup'] === 12 && $job->admin === null);
    }

    public function test_a_fill_from_a_backup_of_the_other_kind_or_into_a_used_project_is_refused(): void
    {
        $this->storeBackup('shop', 12, StoredManifestFixture::backup());
        $this->storeBackup('shop', 13, StoredManifestFixture::backup(['backup' => ['id' => 13]]), skip: ['files.tar.gz']);
        $blog = $this->makeUser('blog', ['mysql_prefix' => 'blog_']);
        $this->makeMainDomain($blog, $blog->domain);
        $this->container('ran', ['deployment_status' => 'success']);
        $this->container('app1');

        $this->assertProblem($this->fill('blog', ['container' => 'shared', 'project' => 'shop', 'backup' => 12]), 422, 'source.backup', 'source_kind_mismatch');
        $this->assertProblem($this->fill('ran', ['container' => 'shared', 'project' => 'shop', 'backup' => 12]), 409, 'source.type', 'project_not_empty');
        $this->assertProblem($this->fill('app1', ['container' => 'shared', 'project' => 'shop', 'backup' => 13]), 422, 'source.backup', 'backup_items_missing');
        $this->assertProblem($this->fill('app1', ['container' => 'shared', 'project' => 'shop', 'backup' => 99]), 422, 'source.backup', 'stored_backup_not_found');
        $this->assertNull($blog->refresh()->getDetails()['source'] ?? null);
        Queue::assertNothingPushed();
    }

    public function test_system_info_lists_the_feature(): void
    {
        $this->assertContains('backup_source_stored', ApiFeatures::ALL);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $skip  items left out of the folder
     */
    private function storeBackup(string $project, int $id, array $document, array $skip = []): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest' && ! in_array($item['file'], $skip, true)) {
                $this->store->objects["engines/{$project}/{$id}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["engines/{$project}/{$id}/manifest.json"] = StoredManifestFixture::json($document);
    }

    private function folderSize(string $folder): int
    {
        $size = 0;
        foreach ($this->store->objects as $key => $contents) {
            $size += str_starts_with($key, "engines/{$folder}/") ? strlen($contents) : 0;
        }

        return $size;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $body
     */
    private function create(string $name, array $source, array $body = []): TestResponse
    {
        return $this->postJson('/api/projects', ['name' => $name, 'domain' => ['name' => "{$name}.test"], 'source' => ['type' => 'backup', ...$source], ...$body]);
    }

    /** @param  array<string, mixed>  $source */
    private function fill(string $username, array $source): TestResponse
    {
        return $this->putJson("/api/projects/{$username}/source", ['source' => ['type' => 'backup', ...$source]]);
    }
}
