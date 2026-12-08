<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Project\Restore\LiveProjectSource;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * A project that still exists, restored from one of its backups: what the restored files and dumps name of it is read as
 * the manifest recorded it when the backup was taken, and from the project as it is now only without a manifest.
 */
class LiveProjectSourceTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->mysql = new RecordingMysql;
        $this->mysql->grants = ['shop_now' => ['shop_app' => 'SELECT']];
        $this->mysql->nativeHashes = ['shop_now' => '*'.str_repeat('E', 40)];
        $this->shop = $this->makeUser('shop', [
            'template' => 'dind',
            'mysql_prefix' => 'shop_',
            'deploy_strategy' => 'dockerfile',
        ], 'renamed.example.test');
        MysqlDatabase::create(['user_id' => $this->shop->id, 'database' => 'shop_app']);
        MysqlUser::create(['user_id' => $this->shop->id, 'user' => 'shop_now']);
    }

    public function test_what_the_backup_recorded_is_read_from_its_manifest(): void
    {
        $source = $this->source(StoredManifestFixture::backup());

        $this->assertSame(['shop_app', 'shop_extra'], $source->databases());
        $this->assertSame(['shop_app', 'shop_ex'], $source->mysqlUsers());
        $this->assertSame(['shop_extra' => 'SELECT, INSERT, UPDATE'], $source->grantsOf('shop_ex'));
        $this->assertSame('*'.str_repeat('B', 40), $source->nativePasswordHash('shop_ex'));
        $this->assertNull($source->nativePasswordHash('shop_now'), 'a user made since the backup signs in to nothing it holds');
        $this->assertTrue($source->ownsAppDatabase());
        $this->assertSame(['deploy_strategy' => 'compose', 'deploy_port' => 8080], $source->deploySnapshot());
    }

    public function test_its_name_kind_template_and_prefix_are_the_projects_which_never_change(): void
    {
        $source = $this->source(StoredManifestFixture::backup(['project' => ['username' => 'shop', 'template' => 'other']]));

        $this->assertSame('shop', $source->username());
        $this->assertTrue($source->runsInContainers());
        $this->assertSame('dind', $source->template());
        $this->assertSame('shop_', $source->mysqlPrefix());
    }

    public function test_a_manifest_without_an_application_database_owns_none(): void
    {
        $source = $this->source(StoredManifestFixture::backup(['mysql' => ['app_database' => null]]));

        $this->assertFalse($source->ownsAppDatabase());
    }

    public function test_without_a_manifest_it_is_read_from_the_project_and_the_server_as_they_are_now(): void
    {
        $source = new LiveProjectSource($this->system(), $this->shop);

        $this->assertSame(['shop_app'], $source->databases());
        $this->assertSame(['shop_now'], $source->mysqlUsers());
        $this->assertSame(['shop_app' => 'SELECT'], $source->grantsOf('shop_now'));
        $this->assertSame('*'.str_repeat('E', 40), $source->nativePasswordHash('shop_now'));
        $this->assertTrue($source->ownsAppDatabase());
        $this->assertSame(['deploy_strategy' => 'dockerfile'], $source->deploySnapshot());
    }

    /** @param  array<string, mixed>  $document */
    private function source(array $document): LiveProjectSource
    {
        return new LiveProjectSource($this->system(), $this->shop, StoredManifest::parse(StoredManifestFixture::json($document)));
    }

    private function system(): System
    {
        return new class ($this->mysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        };
    }
}
