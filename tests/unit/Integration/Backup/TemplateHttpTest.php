<?php

namespace Tests\Integration\Backup;

use App\Jobs\CreateTemplate;
use App\Jobs\DeleteTemplate;
use App\Jobs\FillFromStored;
use App\Jobs\RestoreStoredInto;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Template\WordPressAdmin;
use App\Lib\Host\ApiFeatures;
use App\Models\PgsqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryBackupStore;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * The template routes over a store held in memory: a template is written, read, listed and deleted by name, and a
 * project is made or filled from one, with every refusal answered before a task is queued.
 */
class TemplateHttpTest extends TestCase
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

    public function test_a_template_create_is_a_task_of_the_project_naming_the_store_and_the_name(): void
    {
        $this->makeUser('shop', ['template' => 'dind']);

        $response = $this->postJson('/api/projects/shop/templates', ['container' => $this->container->id, 'name' => 'wp-shop']);

        $response->assertStatus(202);
        $task = Task::query()->findOrFail((int) $response->json('data.id'));
        $this->assertSame('shop', $task->username);
        $this->assertSame('template_create', $task->details['action']);
        $this->assertSame($this->container->id, $task->details['container_id']);
        $this->assertSame('wp-shop', $task->details['name']);
        Queue::assertPushed(CreateTemplate::class, fn (CreateTemplate $job): bool => $job->username === 'shop'
            && $job->containerId === $this->container->id && $job->name === 'wp-shop');
    }

    public function test_the_store_may_be_named_and_a_suspended_project_is_written_as_it_is(): void
    {
        $shop = $this->makeUser('shop', ['template' => 'dind']);
        $shop->status = 'suspended';
        $shop->save();

        $this->postJson('/api/projects/shop/templates', ['container' => 'shared', 'name' => 'starter_1'])->assertStatus(202);

        Queue::assertPushed(CreateTemplate::class);
    }

    public function test_a_name_that_holds_anything_is_refused_with_template_exists(): void
    {
        $this->makeUser('shop', ['template' => 'dind']);
        $this->store->objects['engines/templates/wp-shop/files.tar.gz'] = 'half-written';

        $response = $this->postJson('/api/projects/shop/templates', ['container' => $this->container->id, 'name' => 'wp-shop']);

        $this->assertProblem($response, 409, 'name', 'template_exists');
        Queue::assertNothingPushed();
    }

    /** A project made from the template could not be given the PostgreSQL users that sign in to them. */
    public function test_a_project_with_postgresql_databases_is_not_written_as_a_template(): void
    {
        $shop = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_']);
        PgsqlDatabase::create(['user_id' => $shop->id, 'database' => 'shop_app']);

        $response = $this->postJson('/api/projects/shop/templates', ['container' => $this->container->id, 'name' => 'wp-shop']);

        $this->assertProblem($response, 409, 'project', 'template_pgsql_unsupported');
        $this->assertStringContainsString("Project 'shop' has PostgreSQL databases", (string) $response->json('problems.0.message'));
        Queue::assertNothingPushed();
    }

    public function test_a_name_another_task_is_writing_is_refused_with_template_busy(): void
    {
        $this->makeUser('shop', ['template' => 'dind']);
        $this->makeUser('blog', ['template' => 'dind']);
        Task::start(jobType: CreateTemplate::class, queue: 'default', username: 'blog', details: ['container_id' => $this->container->id, 'name' => 'wp-shop']);

        $response = $this->postJson('/api/projects/shop/templates', ['container' => $this->container->id, 'name' => 'wp-shop']);

        $this->assertProblem($response, 409, 'name', 'template_busy');
    }

    public function test_a_bad_name_or_an_unknown_store_is_refused(): void
    {
        $this->makeUser('shop', ['template' => 'dind']);

        foreach (['Wp-Shop', '-shop', 'shop-', '123', 'a/b', str_repeat('a', 65)] as $name) {
            $response = $this->postJson('/api/projects/shop/templates', ['container' => $this->container->id, 'name' => $name]);
            $response->assertStatus(422);
            $response->assertJsonPath('problems.0.field', 'name');
        }
        $this->assertProblem($this->postJson('/api/projects/shop/templates', ['container' => 'nowhere', 'name' => 'shop']), 422, 'container', 'container_not_found');
        $this->postJson('/api/projects/nobody/templates', ['container' => $this->container->id, 'name' => 'shop'])->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_a_template_reads_back_with_what_its_folder_holds(): void
    {
        $this->storeTemplate('wp-shop', StoredManifestFixture::container(), skip: ['volume-db_data.tar.gz']);
        $this->store->objects['engines/templates/wp-shop/database-shop_extra.sql.gz'] = str_repeat('x', 4);

        $response = $this->getJson("/api/backup-containers/{$this->container->id}/templates/wp-shop");

        $response->assertOk();
        $response->assertJsonPath('data.name', 'wp-shop');
        $response->assertJsonPath('data.container_id', $this->container->id);
        $response->assertJsonPath('data.created_at', '2026-11-30T12:00:00Z');
        $response->assertJsonPath('data.manifest.project.runtime', 'container');
        $response->assertJsonPath('data.items_present', ['files.tar.gz', 'panelalpha.tar.gz', 'database-shop_app.sql.gz']);
        $response->assertJsonPath('data.missing', ['volume-db_data.tar.gz', 'database-shop_extra.sql.gz']);
        $this->assertSame(array_sum(array_map(strlen(...), $this->store->objects)), $response->json('data.size_bytes'));
        $this->getJson('/api/backup-containers/shared/templates/wp-shop')->assertOk();
    }

    public function test_a_name_without_a_manifest_is_not_found_and_a_manifest_this_engine_does_not_take_is_refused(): void
    {
        $this->store->objects['engines/templates/half/files.tar.gz'] = 'x';
        $this->store->objects['engines/templates/bad/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container(['schema_version' => 9]));

        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/templates/half"), 404, 'name', 'template_not_found');
        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/templates/none"), 404, 'name', 'template_not_found');
        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/templates/BAD"), 404, 'name', 'template_not_found');
        $this->store->objects['engines/templates/odd/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container(['backup' => ['kind' => 'manual']]));
        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/templates/bad"), 422, 'name', 'manifest_schema_unsupported');
        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/templates/odd"), 422, 'name', 'manifest_invalid');
        $this->getJson('/api/backup-containers/999/templates/bad')->assertNotFound();
    }

    public function test_the_list_reads_every_folder_under_templates_and_nothing_else(): void
    {
        $this->storeTemplate('wp-shop', StoredManifestFixture::container());
        $this->store->objects['engines/templates/half/files.tar.gz'] = 'abc';
        $this->store->objects['engines/shop/12/files.tar.gz'] = 'a backup, not a template';
        $this->store->objects['engines/templates/Not-A-Name/manifest.json'] = '{}';

        $response = $this->getJson("/api/backup-containers/{$this->container->id}/templates");

        $response->assertOk();
        $this->assertSame([
            ['name' => 'half', 'complete' => false, 'size_bytes' => 3, 'encryption' => null],
            ['name' => 'wp-shop', 'complete' => true, 'size_bytes' => $this->folderSize('wp-shop'), 'encryption' => null],
        ], $response->json('data'));
    }

    public function test_the_list_names_a_template_whose_manifest_is_not_taken_with_the_reason(): void
    {
        $this->storeTemplate('good', StoredManifestFixture::container());
        $this->store->objects['engines/templates/later/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container(['schema_version' => 9]));
        $this->store->objects['engines/templates/odd/manifest.json'] = StoredManifestFixture::json(StoredManifestFixture::container(['backup' => ['kind' => 'manual']]));

        $response = $this->getJson("/api/backup-containers/{$this->container->id}/templates");

        $response->assertOk();
        $this->assertSame(['good', 'later', 'odd'], array_column($response->json('data'), 'name'));
        $this->assertSame([null, null, null], array_column($response->json('data'), 'encryption'));
        $this->assertSame(
            [null, 'manifest_schema_unsupported', 'manifest_invalid'],
            array_map(static fn (array $row): ?string => $row['error'] ?? null, $response->json('data')),
        );
        $this->assertArrayNotHasKey('error', $response->json('data.0'));
    }

    public function test_a_store_that_cannot_be_read_is_a_502(): void
    {
        $this->app->instance(StoredBackups::class, new StoredBackups(fn () => throw new \RuntimeException('connection refused')));

        $this->assertProblem($this->getJson("/api/backup-containers/{$this->container->id}/templates"), 502, 'container', 'store_unreachable');
    }

    public function test_a_delete_is_a_task_that_names_no_project_and_an_empty_name_is_not_found(): void
    {
        $this->storeTemplate('wp-shop', StoredManifestFixture::container());

        $response = $this->deleteJson("/api/backup-containers/{$this->container->id}/templates/wp-shop");

        $response->assertStatus(202);
        $task = Task::query()->findOrFail((int) $response->json('data.id'));
        $this->assertNull($task->username);
        $this->assertSame('template_delete', $task->details['action']);
        Queue::assertPushed(DeleteTemplate::class, fn (DeleteTemplate $job): bool => $job->containerId === $this->container->id && $job->name === 'wp-shop');
        $this->assertProblem($this->deleteJson("/api/backup-containers/{$this->container->id}/templates/wp-shop"), 409, 'name', 'template_busy');
        $this->assertProblem($this->deleteJson("/api/backup-containers/{$this->container->id}/templates/none"), 404, 'name', 'template_not_found');
    }

    /** Its items are read as the task runs, so deleting them would leave the new project half-restored. */
    public function test_a_template_a_project_is_being_made_from_is_not_deleted_until_that_task_ends(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());
        $created = $this->postJson('/api/projects', [
            'name' => 'copyproj',
            'domain' => ['name' => 'copyproj.test'],
            'source' => ['type' => 'template', 'container' => (string) $this->container->id, 'name' => 'app'],
        ]);
        $this->assertSame(202, $created->getStatusCode(), (string) $created->getContent());

        $response = $this->deleteJson("/api/backup-containers/{$this->container->id}/templates/app");

        $this->assertProblem($response, 409, 'name', 'template_in_use');
        $this->assertStringContainsString("into project 'copyproj'", (string) $response->json('problems.0.message'));
        Queue::assertNotPushed(DeleteTemplate::class);
        Task::query()->findOrFail((int) $created->json('data.id'))->update(['status' => Task::STATUS_COMPLETED]);
        $this->deleteJson("/api/backup-containers/{$this->container->id}/templates/app")->assertStatus(202);
    }

    public function test_no_project_is_made_from_a_template_whose_delete_is_queued(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());
        $this->deleteJson("/api/backup-containers/{$this->container->id}/templates/app")->assertStatus(202);

        $response = $this->postJson('/api/projects', [
            'name' => 'copyproj',
            'domain' => ['name' => 'copyproj.test'],
            'source' => ['type' => 'template', 'container' => (string) $this->container->id, 'name' => 'app'],
        ]);

        $this->assertProblem($response, 409, 'source.name', 'template_busy');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNotPushed(RestoreStoredInto::class);
    }

    public function test_a_new_project_is_made_from_a_container_template_as_a_container_project(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());

        $response = $this->postJson('/api/projects', [
            'name' => 'copyproj',
            'domain' => ['name' => 'copyproj.test'],
            'source' => ['type' => 'template', 'container' => (string) $this->container->id, 'name' => 'app'],
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('dind', $target->getTemplate());
        $this->assertSame('pending', $target->asyncStatus()['restore']);
        $this->assertSame('compose', $target->getDeployStrategy());
        $this->assertSame(['type' => 'template', 'container' => $this->container->id, 'name' => 'app'], $target->getDetails()['source']);
        $this->assertNotSame('suspended', $target->status, 'the template was written from a suspended project');
        $task = Task::query()->findOrFail((int) $response->json('data.id'));
        $this->assertSame('copyproj', $task->username);
        $this->assertSame('create_from_template', $task->details['action']);
        $this->assertSame('copyproj.test', $task->details['domain']);
        Queue::assertPushed(RestoreStoredInto::class, static fn (RestoreStoredInto $job): bool => $job->targetUsername === 'copyproj'
            && $job->source['name'] === 'app' && $job->admin === null);
    }

    /** The panel sends no name, as it does for every other source. */
    public function test_a_project_made_from_a_template_without_a_name_is_named_after_its_domain(): void
    {
        $this->storeTemplate('wp', StoredManifestFixture::wordPress());

        $response = $this->postJson('/api/projects', [
            'domain' => ['name' => 'shop.test'],
            'source' => [
                'type' => 'template',
                'container' => 'shared',
                'name' => 'wp',
                'wordpress' => ['admin_user' => 'owner', 'admin_email' => 'owner@example.test', 'admin_password' => 'a long passphrase'],
            ],
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $target = User::findByUsername('shop');
        $this->assertNotNull($target);
        $this->assertSame(['type' => 'template', 'container' => $this->container->id, 'name' => 'wp'], $target->getDetails()['source']);
        Queue::assertPushed(RestoreStoredInto::class, static fn (RestoreStoredInto $job): bool => $job->targetUsername === 'shop');
    }

    public function test_a_wordpress_template_needs_its_administrator_and_seals_the_password_in_the_job(): void
    {
        $this->storeTemplate('wp', StoredManifestFixture::wordPress());
        $source = ['type' => 'template', 'container' => 'shared', 'name' => 'wp'];

        $missing = $this->postJson('/api/projects', ['name' => 'blog', 'domain' => ['name' => 'blog.test'], 'source' => $source]);
        $this->assertProblem($missing, 422, 'source.wordpress', 'source_wordpress_required');
        $this->assertNull(User::findByUsername('blog'));

        $admin = ['admin_user' => 'owner', 'admin_email' => 'owner@example.test', 'admin_password' => 'a long passphrase'];
        $response = $this->postJson('/api/projects', ['name' => 'blog', 'domain' => ['name' => 'blog.test'], 'source' => [...$source, 'wordpress' => $admin]]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNotSame('dind', User::findByUsername('blog')?->getTemplate(), 'a PHP hosting template makes a PHP hosting project');
        $this->assertStringNotContainsString('a long passphrase', (string) json_encode(Task::query()->findOrFail((int) $response->json('data.id'))->details));
        Queue::assertPushed(RestoreStoredInto::class, static function (RestoreStoredInto $job): bool {
            $unsealed = WordPressAdmin::unsealed($job->admin);

            return ! str_contains((string) json_encode($job->admin), 'a long passphrase')
                && $unsealed?->password === 'a long passphrase' && $unsealed->email === 'owner@example.test';
        });
    }

    public function test_the_template_source_is_checked_before_anything_is_created(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());
        $body = fn (array $source): array => ['name' => 'copyproj', 'domain' => ['name' => 'copyproj.test'], 'source' => ['type' => 'template', ...$source]];

        $this->assertProblem($this->postJson('/api/projects', $body(['container' => 'shared', 'name' => 'none'])), 422, 'source.name', 'template_not_found');
        $this->assertProblem($this->postJson('/api/projects', $body(['container' => 'nowhere', 'name' => 'app'])), 422, 'source.container', 'container_not_found');
        $this->assertProblem($this->postJson('/api/projects', $body(['container' => 'shared', 'name' => 'App!'])), 422, 'source.name', 'template_name_invalid');
        $this->assertProblem(
            $this->postJson('/api/projects', $body(['container' => 'shared', 'name' => 'app', 'wordpress' => ['admin_user' => 'a', 'admin_email' => 'a@example.test', 'admin_password' => 'long enough']])),
            422, 'source.wordpress', 'field_not_allowed',
        );
        $this->assertProblem($this->postJson('/api/projects', [...$body(['container' => 'shared', 'name' => 'app']), 'runtime' => 'container']), 422, 'runtime', 'field_not_allowed');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_database_name_the_server_already_has_is_a_409(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());
        $this->mysql->existingDatabases = ['copyproj_extra'];

        $response = $this->postJson('/api/projects', [
            'name' => 'copyproj',
            'domain' => ['name' => 'copyproj.test'],
            'source' => ['type' => 'template', 'container' => 'shared', 'name' => 'app'],
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'database_exists');
        $this->assertNull(User::findByUsername('copyproj'));
    }

    /** One another engine wrote: neither a new project nor a fill takes its PostgreSQL databases. */
    public function test_a_template_holding_a_postgresql_database_makes_and_fills_no_project(): void
    {
        $document = StoredManifestFixture::container();
        array_splice($document['items'], 5, 0, [StoredManifestFixture::item('pgsql-database-shop_pg.sql.gz', 'pgsql_database', 'shop_pg', 7)]);
        $this->storeTemplate('app', $document);
        $this->container('app1');

        $created = $this->postJson('/api/projects', [
            'name' => 'copyproj',
            'domain' => ['name' => 'copyproj.test'],
            'source' => ['type' => 'template', 'container' => 'shared', 'name' => 'app'],
        ]);

        $this->assertProblem($created, 422, 'source.name', 'restore_into_pgsql_unsupported');
        $this->assertProblem($this->fill('app1', ['container' => 'shared', 'name' => 'app']), 422, 'source.name', 'restore_into_pgsql_unsupported');
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertNull(User::findByUsername('app1')?->getDetails()['source'] ?? null);
        Queue::assertNothingPushed();
    }

    public function test_an_empty_project_is_filled_from_a_template_of_its_kind(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());
        $this->container('app1');

        $response = $this->fill('app1', ['container' => 'shared', 'name' => 'app']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.details.action', 'fill_from_template');
        $this->assertSame(['type' => 'template', 'container' => $this->container->id, 'name' => 'app'], User::findByUsername('app1')?->getDetails()['source']);
        Queue::assertPushed(FillFromStored::class, static fn (FillFromStored $job): bool => $job->targetUsername === 'app1' && $job->source['name'] === 'app');
    }

    public function test_a_fill_from_a_template_of_the_other_kind_or_into_a_used_project_is_refused(): void
    {
        $this->storeTemplate('app', StoredManifestFixture::container());
        $this->storeTemplate('wp', StoredManifestFixture::wordPress());
        $blog = $this->makeUser('blog', ['mysql_prefix' => 'blog_']);
        $this->makeMainDomain($blog, $blog->domain);
        $this->container('ran', ['deployment_status' => 'success']);
        $admin = ['admin_user' => 'owner', 'admin_email' => 'owner@example.test', 'admin_password' => 'a long passphrase'];

        $this->assertProblem($this->fill('blog', ['container' => 'shared', 'name' => 'app']), 422, 'source.name', 'source_kind_mismatch');
        $this->assertProblem($this->fill('ran', ['container' => 'shared', 'name' => 'app']), 409, 'source.type', 'project_not_empty');
        $this->assertProblem($this->fill('ran', ['container' => 'shared', 'name' => 'wp', 'wordpress' => $admin]), 422, 'source.name', 'source_kind_mismatch');
        $this->assertNull($blog->refresh()->getDetails()['source'] ?? null);
        Queue::assertNothingPushed();
    }

    public function test_system_info_lists_the_feature(): void
    {
        $this->assertContains('backup_templates', ApiFeatures::ALL);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $skip  items left out of the folder
     */
    private function storeTemplate(string $name, array $document, array $skip = []): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest' && ! in_array($item['file'], $skip, true)) {
                $this->store->objects["engines/templates/{$name}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["engines/templates/{$name}/manifest.json"] = StoredManifestFixture::json($document);
    }

    private function folderSize(string $name): int
    {
        $size = 0;
        foreach ($this->store->objects as $key => $contents) {
            $size += str_starts_with($key, "engines/templates/{$name}/") ? strlen($contents) : 0;
        }

        return $size;
    }

    /** @param  array<string, mixed>  $source */
    private function fill(string $username, array $source): TestResponse
    {
        return $this->putJson("/api/projects/{$username}/source", ['source' => ['type' => 'template', ...$source]]);
    }
}
