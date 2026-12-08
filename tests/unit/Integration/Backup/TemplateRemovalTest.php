<?php

namespace Tests\Integration\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Lib\Backup\Template\TemplateRemoval;
use App\Models\BackupContainer;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A template's delete: its items, then its manifest, then its folder, and nothing beside it. */
class TemplateRemovalTest extends TestCase
{
    use InMemoryDatabase;

    private FakeStorage $store;

    /** @var list<string> */
    private array $deleted = [];

    private BackupContainer $container;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->store = new FakeStorage;
        $this->container = BackupContainer::query()->create(['name' => 'shared', 'driver' => 'local', 'location' => '/srv/backups', 'credentials' => null]);
    }

    public function test_the_manifest_is_deleted_after_every_item_and_nothing_else_is_touched(): void
    {
        $this->store->objects = [
            'templates/shop/manifest.json' => '{}',
            'templates/shop/database-shop_app.sql.gz' => 'db',
            'templates/shop/files.tar.gz' => 'files',
            'templates/shop2/manifest.json' => '{}',
            'shop/7/files.tar.gz' => 'a backup',
        ];

        $this->removal()->remove($this->container, 'shop');

        $this->assertSame('templates/shop/manifest.json', end($this->deleted));
        $this->assertCount(3, $this->deleted);
        $this->assertSame(['templates/shop2/manifest.json', 'shop/7/files.tar.gz'], array_keys($this->store->objects));
        $this->assertSame(['templates/shop/'], $this->store->deletePrefixCalls);
    }

    public function test_a_store_that_kept_part_of_the_template_fails_the_delete(): void
    {
        $this->store->objects = ['templates/shop/manifest.json' => '{}', 'templates/shop/files.tar.gz' => 'files'];
        $removal = $this->removal(keep: 'templates/shop/files.tar.gz');

        $this->expectExceptionMessage("The store kept part of template 'shop'; delete it again.");

        $removal->remove($this->container, 'shop');
    }

    private function removal(?string $keep = null): TemplateRemoval
    {
        $storage = new class($this->store, $this->deleted, $keep) implements BackupStorage
        {
            /** @param  list<string>  $deleted */
            public function __construct(private readonly FakeStorage $store, private array &$deleted, private readonly ?string $keep) {}

            public function put(string $key, $stream): void
            {
                $this->store->put($key, $stream);
            }

            public function readStream(string $key)
            {
                return $this->store->readStream($key);
            }

            public function delete(string $key): void
            {
                $this->deleted[] = $key;
                if ($key !== $this->keep) {
                    $this->store->delete($key);
                }
            }

            public function deletePrefix(string $prefix): void
            {
                $this->store->deletePrefix($prefix);
            }

            public function listFiles(string $prefix): array
            {
                return $this->store->listFiles($prefix);
            }

            public function exists(string $key): bool
            {
                return $this->store->exists($key);
            }

            public function size(string $key): int
            {
                return $this->store->size($key);
            }

            public function test(): void {}
        };

        return new TemplateRemoval(new TemplateLibrary(new StoredBackups(static fn (): BackupStorage => $storage)));
    }
}
