<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Stored\ProjectBackupLocation;
use App\Lib\Backup\Stored\StoredManifest;
use App\Models\BackupContainer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/** Where a project's backup is read from: only a project name and a backup id ever make a key. */
class ProjectBackupLocationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
    }

    public function test_it_is_the_folder_every_engine_files_the_backup_in(): void
    {
        $prefixed = ProjectBackupLocation::named(self::store(['prefix' => 'engines/a/']), 'shop', '12');
        $bare = ProjectBackupLocation::named(self::store(null), 'shop', '12');

        $this->assertSame('engines/a/shop/12/', $prefixed?->prefix());
        $this->assertSame('engines/a/shop/12/manifest.json', $prefixed?->manifestKey());
        $this->assertSame('shop/12/home.tar.gz', $bare?->key('home.tar.gz'));
        $this->assertSame(['type' => 'backup', 'container' => 7, 'project' => 'shop', 'backup' => 12], $bare?->source());
        $this->assertSame("backup 12 of 'shop'", $bare?->label());
        $this->assertTrue($bare?->keepsIdentity());
    }

    #[DataProvider('notNames')]
    public function test_anything_but_a_project_name_and_a_number_names_nothing(string $project, string $backup): void
    {
        $this->assertNull(ProjectBackupLocation::named(self::store(null), $project, $backup));
    }

    /** @return iterable<string, array{string, string}> */
    public static function notNames(): iterable
    {
        yield 'a parent folder' => ['..', '12'];
        yield 'a path' => ['shop/12', '1'];
        yield 'an upper-case name' => ['Shop', '12'];
        yield 'an empty name' => ['', '12'];
        yield 'a word for an id' => ['shop', 'latest'];
        yield 'a leading zero' => ['shop', '012'];
        yield 'zero' => ['shop', '0'];
        yield 'a negative id' => ['shop', '-1'];
        yield 'an id with a path' => ['shop', '12/../13'];
        yield 'an id with a newline' => ['shop', "12\n"];
        yield 'an id too long to be one' => ['shop', str_repeat('9', 19)];
    }

    public function test_it_holds_only_the_manifest_of_its_own_project_and_backup(): void
    {
        $location = new ProjectBackupLocation(self::store(null), 'shop', 12);
        $location->assertHolds(self::manifest(StoredManifestFixture::backup()));

        foreach ([
            StoredManifestFixture::container(),
            StoredManifestFixture::backup(['backup' => ['id' => 13]]),
            StoredManifestFixture::backup(['project' => ['username' => 'blog']]),
        ] as $document) {
            try {
                $location->assertHolds(self::manifest($document));
                $this->fail('Took the manifest of '.json_encode($document['backup']));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    /** @param  array<string, mixed>  $document */
    private static function manifest(array $document): StoredManifest
    {
        return StoredManifest::parse(StoredManifestFixture::json($document));
    }

    /** @param  array<string, string>|null  $credentials */
    private static function store(?array $credentials): BackupContainer
    {
        $container = new BackupContainer;
        $container->id = 7;
        $container->credentials = $credentials;

        return $container;
    }
}
