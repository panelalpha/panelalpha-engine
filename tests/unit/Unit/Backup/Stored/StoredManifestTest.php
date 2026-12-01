<?php

namespace Tests\Unit\Backup\Stored;

use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Backup\Stored\UnsupportedManifestVersion;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StoredManifestFixture;

/** A manifest in a backup store read as untrusted input: what a restore takes from it, and what refuses it. */
class StoredManifestTest extends TestCase
{
    public function test_a_container_template_is_read_as_the_restore_uses_it(): void
    {
        $json = StoredManifestFixture::json(StoredManifestFixture::container());
        $manifest = StoredManifest::parse($json);

        $this->assertSame('container', $manifest->runtime());
        $this->assertTrue($manifest->runsInContainers());
        $this->assertSame('shop', $manifest->username());
        $this->assertSame('/home/shop', $manifest->homeDir());
        $this->assertSame(1201, $manifest->uid());
        $this->assertSame('shop_', $manifest->mysqlPrefix());
        $this->assertSame(['shop_app', 'shop_extra'], $manifest->databases());
        $this->assertSame('shop_app', $manifest->appDatabase());
        $this->assertSame(['shop_app', 'shop_ex'], $manifest->mysqlUsers());
        $this->assertSame('mysql_native_password', $manifest->pluginOf('shop_ex'));
        $this->assertSame('*'.str_repeat('B', 40), $manifest->passwordHashOf('shop_ex'));
        $this->assertSame(['shop_extra' => 'SELECT, INSERT, UPDATE'], $manifest->grantsOf('shop_ex'));
        $this->assertSame(['deploy_strategy' => 'compose', 'deploy_port' => 8080], $manifest->deploySnapshot());
        $this->assertSame('/shop.example.test/public_html', $manifest->mainDocumentRoot());
        $this->assertFalse($manifest->isWordPress());
        $this->assertSame(hash('sha256', $json), $manifest->sha256());
        $this->assertSame(185, $manifest->sizeBytes());
        $this->assertSame(['files.tar.gz', 'panelalpha.tar.gz', 'volume-db_data.tar.gz', 'database-shop_app.sql.gz', 'database-shop_extra.sql.gz'], $manifest->files());
        $this->assertSame('project_db_data', $manifest->items()[2]['docker_name']);
    }

    public function test_a_php_hosting_wordpress_template_carries_its_site_and_versions(): void
    {
        $manifest = StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::wordPress()));

        $this->assertFalse($manifest->runsInContainers());
        $this->assertTrue($manifest->isWordPress());
        $this->assertSame('6.8.1', $manifest->wordPress()['version']);
        $this->assertSame('9.4.2', $manifest->wordPress()['woocommerce']['version']);
        $this->assertSame('/home/shop/shop.example.test/public_html', $manifest->appPath());
        $this->assertSame('home', $manifest->items()[0]['scope']);
    }

    public function test_a_hash_that_is_not_a_native_password_one_is_never_carried(): void
    {
        $users = StoredManifestFixture::container()['mysql']['users'];
        $users[1]['sign_in']['authentication_string'] = "*'; DROP USER root; --";

        $manifest = StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::container(['mysql' => ['users' => $users]])));

        $this->assertNull($manifest->passwordHashOf('shop_ex'));
    }

    /** @param  array<string, mixed>  $document */
    #[DataProvider('refused')]
    public function test_a_manifest_is_refused(array $document, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        StoredManifest::parse(StoredManifestFixture::json($document));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function refused(): iterable
    {
        $container = StoredManifestFixture::container();
        $users = $container['mysql']['users'];
        $grant = $users;
        $grant[1]['grants']['shop_extra'] = 'ALL PRIVILEGES ON *.* TO root; GRANT SELECT';
        $outsider = $users;
        $outsider[1]['name'] = 'root';
        $items = $container['items'];

        yield 'an earlier schema' => [StoredManifestFixture::container(['schema_version' => 0]), 'reads manifest schema_version 1'];
        yield 'a later schema' => [StoredManifestFixture::container(['schema_version' => 3]), 'written by a later engine'];
        yield 'a kind that is not one' => [StoredManifestFixture::container(['backup' => ['kind' => '../x']]), 'backup.kind'];
        yield 'a backup id that is not one' => [StoredManifestFixture::backup(['backup' => ['id' => '12/..']]), 'backup.id'];
        yield 'incomplete that is not a list' => [StoredManifestFixture::container(['incomplete' => 'no']), 'incomplete must be a list'];
        yield 'an incomplete entry without a section' => [StoredManifestFixture::container(['incomplete' => [['error' => 'x']]]), 'names no section'];
        yield 'an unknown runtime' => [StoredManifestFixture::container(['project' => ['runtime' => 'vm']]), 'project.runtime'];
        yield 'a home with a parent folder' => [StoredManifestFixture::container(['project' => ['home_dir' => '/home/../etc']]), 'project.home_dir'];
        yield 'a relative home' => [StoredManifestFixture::container(['project' => ['home_dir' => 'home/shop']]), 'project.home_dir'];
        yield 'a domain that is not one' => [StoredManifestFixture::container(['project' => ['domain' => 'shop example']]), 'project.domain'];
        yield 'a prefix that is not one' => [StoredManifestFixture::container(['mysql' => ['prefix' => 'shop`; --']]), 'mysql.prefix'];
        yield 'a database outside the prefix' => [StoredManifestFixture::container(['mysql' => ['databases' => ['mysql']]]), 'under its prefix'];
        yield 'a user outside the prefix' => [StoredManifestFixture::container(['mysql' => ['users' => $outsider]]), 'mysql.users'];
        yield 'a grant that is not a privilege' => [StoredManifestFixture::container(['mysql' => ['users' => $grant]]), 'not a database privilege'];
        yield 'an env var name' => [StoredManifestFixture::container(['environment' => ['env_vars' => ['A=B' => 'x']]]), 'env_vars'];
        yield 'an item it does not hold' => [StoredManifestFixture::container(['items' => [...$items, StoredManifestFixture::item('../../etc/passwd', 'files', 'files', 1)]]), 'is not one a backup of its runtime holds'];
        yield 'a database item name' => [StoredManifestFixture::container(['items' => [...$items, StoredManifestFixture::item('database-a;b.sql.gz', 'database', 'a;b', 1)]]), 'is not one a backup of its runtime holds'];
        yield 'an item twice' => [StoredManifestFixture::container(['items' => [...$items, $items[0]]]), 'one file twice'];
        yield 'no checksum' => [StoredManifestFixture::container(['items' => [['file' => 'files.tar.gz', 'type' => 'files', 'name' => 'files', 'size_bytes' => 1, 'sha256' => 'x']]]), 'no checksum and size'];
        yield 'a home archive in a container template' => [StoredManifestFixture::container(['items' => [StoredManifestFixture::item('home.tar.gz', 'files', 'home', 1)]]), 'is not one a backup of its runtime holds'];
        yield 'too many items' => [StoredManifestFixture::container(['items' => array_fill(0, StoredManifest::MAX_ITEMS + 1, $items[0])]), 'at most 256 items'];
        yield 'a WordPress address' => [StoredManifestFixture::wordPress(['wordpress' => ['home' => 'javascript:alert(1)']]), 'wordpress.home'];
        yield 'a WordPress path' => [StoredManifestFixture::wordPress(['wordpress' => ['install_path' => '../../etc']]), 'wordpress.install_path'];
        yield 'a WooCommerce version' => [StoredManifestFixture::wordPress(['wordpress' => ['woocommerce' => ['version' => '1;rm']]]), 'woocommerce.version'];
    }

    public function test_a_later_schema_is_told_apart_from_a_manifest_that_is_wrong(): void
    {
        $this->expectException(UnsupportedManifestVersion::class);

        StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::container(['schema_version' => 3])));
    }

    /** @param  array<string, mixed>  $document */
    #[DataProvider('notTemplates')]
    public function test_a_template_describes_a_whole_project(array $document, string $reason): void
    {
        $manifest = StoredManifest::parse(StoredManifestFixture::json($document));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        $manifest->assertTemplate();
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function notTemplates(): iterable
    {
        $items = StoredManifestFixture::container()['items'];

        yield 'a regular backup' => [StoredManifestFixture::container(['backup' => ['kind' => 'manual']]), 'does not describe a template'];
        yield 'files only' => [StoredManifestFixture::container(['backup' => ['contents' => ['files' => true, 'databases' => false]]]), 'both the files and the databases'];
        yield 'an incomplete one' => [StoredManifestFixture::container(['incomplete' => [['section' => 'domains', 'error' => 'x']]]), 'every part'];
        yield 'no files' => [StoredManifestFixture::container(['items' => [$items[3]]]), 'no files to restore'];
    }

    public function test_a_projects_backup_is_read_with_its_kind_id_contents_and_what_it_could_not_describe(): void
    {
        $whole = StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::backup()));
        $partial = StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::backup([
            'backup' => ['kind' => 'scheduled', 'contents' => ['files' => false, 'databases' => true]],
            'items' => [StoredManifestFixture::item('database-shop_app.sql.gz', 'database', 'shop_app', 20)],
            'incomplete' => [['section' => 'cron', 'error' => 'crontab unreadable']],
        ])));

        $this->assertFalse($whole->isTemplate());
        $this->assertSame(['manual', 12, true, []], [$whole->kind(), $whole->backupId(), $whole->isWhole(), $whole->incomplete()]);
        $this->assertSame(['files' => false, 'databases' => true], $partial->contents());
        $this->assertSame(['scheduled', false, ['cron']], [$partial->kind(), $partial->isWhole(), $partial->incomplete()]);
        StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::container()))->assertTemplate();
    }

    public function test_a_manifest_that_is_not_an_object_or_too_large_is_refused(): void
    {
        foreach (['[]', 'null', '"x"', str_repeat(' ', StoredManifest::MAX_BYTES + 1)] as $json) {
            try {
                StoredManifest::parse($json);
                $this->fail('Accepted '.substr($json, 0, 10));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
