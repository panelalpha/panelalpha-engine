<?php

namespace Tests\Integration\Backup;

use App\Jobs\RestoreStoredInto;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryBackupStore;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * A project made from a filed backup makes its databases within the MySQL databases limit it is given, and is refused
 * before anything is created when the backup holds more. A container backup's application database is not counted.
 */
class StoredBackupDatabaseLimitHttpTest extends TestCase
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

    public function test_a_container_backup_with_another_database_is_refused_at_a_limit_of_zero(): void
    {
        $this->storeBackup(StoredManifestFixture::backup());

        $response = $this->create('copyproj', ['mysql_databases' => 0]);

        $this->assertProblem($response, 422, 'limits.mysql_databases', 'backup_exceeds_mysql_databases_limit');
        $response->assertJsonPath('problems.0.databases', 1);
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertSame([], $this->mysql->recorded());
        Queue::assertNotPushed(RestoreStoredInto::class);
    }

    public function test_a_php_hosting_backup_with_more_databases_than_the_limit_is_refused(): void
    {
        $this->storeBackup(StoredManifestFixture::backup([], StoredManifestFixture::wordPress()));

        $response = $this->create('copyproj', ['mysql_databases' => 1]);

        $this->assertProblem($response, 422, 'limits.mysql_databases', 'backup_exceeds_mysql_databases_limit');
        $response->assertJsonPath('problems.0.databases', 2);
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNotPushed(RestoreStoredInto::class);
    }

    public function test_a_backup_within_the_limit_is_made(): void
    {
        $this->storeBackup(StoredManifestFixture::backup());

        $response = $this->create('copyproj', ['mysql_databases' => 1]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RestoreStoredInto::class);
    }

    /** @param  array<string, mixed>  $document */
    private function storeBackup(array $document): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest') {
                $this->store->objects["engines/shop/12/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects['engines/shop/12/manifest.json'] = StoredManifestFixture::json($document);
    }

    /** @param  array<string, int>  $limits */
    private function create(string $name, array $limits): TestResponse
    {
        return $this->postJson('/api/projects', [
            'name' => $name,
            'domain' => ['name' => "{$name}.test"],
            'source' => ['type' => 'backup', 'container' => 'shared', 'project' => 'shop', 'backup' => 12],
            'limits' => $limits,
        ]);
    }
}
