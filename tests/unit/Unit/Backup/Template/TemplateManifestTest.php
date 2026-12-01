<?php

namespace Tests\Unit\Backup\Template;

use App\Lib\Backup\Template\TemplateManifest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TemplateManifestFixture;

/** A template's manifest read as untrusted input: what a restore takes from it, and what refuses it. */
class TemplateManifestTest extends TestCase
{
    public function test_a_container_template_is_read_as_the_restore_uses_it(): void
    {
        $json = TemplateManifestFixture::json(TemplateManifestFixture::container());
        $manifest = TemplateManifest::parse($json);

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
        $manifest = TemplateManifest::parse(TemplateManifestFixture::json(TemplateManifestFixture::wordPress()));

        $this->assertFalse($manifest->runsInContainers());
        $this->assertTrue($manifest->isWordPress());
        $this->assertSame('6.8.1', $manifest->wordPress()['version']);
        $this->assertSame('9.4.2', $manifest->wordPress()['woocommerce']['version']);
        $this->assertSame('/home/shop/shop.example.test/public_html', $manifest->appPath());
        $this->assertSame('home', $manifest->items()[0]['scope']);
    }

    public function test_a_hash_that_is_not_a_native_password_one_is_never_carried(): void
    {
        $users = TemplateManifestFixture::container()['mysql']['users'];
        $users[1]['sign_in']['authentication_string'] = "*'; DROP USER root; --";

        $manifest = TemplateManifest::parse(TemplateManifestFixture::json(TemplateManifestFixture::container(['mysql' => ['users' => $users]])));

        $this->assertNull($manifest->passwordHashOf('shop_ex'));
    }

    /** @param  array<string, mixed>  $document */
    #[DataProvider('refused')]
    public function test_a_manifest_is_refused(array $document, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        TemplateManifest::parse(TemplateManifestFixture::json($document));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function refused(): iterable
    {
        $container = TemplateManifestFixture::container();
        $users = $container['mysql']['users'];
        $grant = $users;
        $grant[1]['grants']['shop_extra'] = 'ALL PRIVILEGES ON *.* TO root; GRANT SELECT';
        $outsider = $users;
        $outsider[1]['name'] = 'root';
        $items = $container['items'];

        yield 'another schema' => [TemplateManifestFixture::container(['schema_version' => 2]), 'schema_version 1 only'];
        yield 'a regular backup' => [TemplateManifestFixture::container(['backup' => ['kind' => 'manual']]), 'does not describe a template'];
        yield 'files only' => [TemplateManifestFixture::container(['backup' => ['contents' => ['files' => true, 'databases' => false]]]), 'both the files and the databases'];
        yield 'an incomplete one' => [TemplateManifestFixture::container(['incomplete' => [['section' => 'domains', 'error' => 'x']]]), 'every part'];
        yield 'an unknown runtime' => [TemplateManifestFixture::container(['project' => ['runtime' => 'vm']]), 'project.runtime'];
        yield 'a home with a parent folder' => [TemplateManifestFixture::container(['project' => ['home_dir' => '/home/../etc']]), 'project.home_dir'];
        yield 'a relative home' => [TemplateManifestFixture::container(['project' => ['home_dir' => 'home/shop']]), 'project.home_dir'];
        yield 'a domain that is not one' => [TemplateManifestFixture::container(['project' => ['domain' => 'shop example']]), 'project.domain'];
        yield 'a prefix that is not one' => [TemplateManifestFixture::container(['mysql' => ['prefix' => 'shop`; --']]), 'mysql.prefix'];
        yield 'a database outside the prefix' => [TemplateManifestFixture::container(['mysql' => ['databases' => ['mysql']]]), 'under its prefix'];
        yield 'a user outside the prefix' => [TemplateManifestFixture::container(['mysql' => ['users' => $outsider]]), 'mysql.users'];
        yield 'a grant that is not a privilege' => [TemplateManifestFixture::container(['mysql' => ['users' => $grant]]), 'not a database privilege'];
        yield 'an env var name' => [TemplateManifestFixture::container(['environment' => ['env_vars' => ['A=B' => 'x']]]), 'env_vars'];
        yield 'an item it does not hold' => [TemplateManifestFixture::container(['items' => [...$items, TemplateManifestFixture::item('../../etc/passwd', 'files', 'files', 1)]]), 'is not one a template'];
        yield 'a database item name' => [TemplateManifestFixture::container(['items' => [...$items, TemplateManifestFixture::item('database-a;b.sql.gz', 'database', 'a;b', 1)]]), 'is not one a template'];
        yield 'an item twice' => [TemplateManifestFixture::container(['items' => [...$items, $items[0]]]), 'one file twice'];
        yield 'no checksum' => [TemplateManifestFixture::container(['items' => [['file' => 'files.tar.gz', 'type' => 'files', 'name' => 'files', 'size_bytes' => 1, 'sha256' => 'x']]]), 'no checksum and size'];
        yield 'no files' => [TemplateManifestFixture::container(['items' => [$items[3]]]), 'no files to restore'];
        yield 'a home archive in a container template' => [TemplateManifestFixture::container(['items' => [TemplateManifestFixture::item('home.tar.gz', 'files', 'home', 1)]]), 'is not one a template'];
        yield 'too many items' => [TemplateManifestFixture::container(['items' => array_fill(0, TemplateManifest::MAX_ITEMS + 1, $items[0])]), 'at most 256 items'];
        yield 'a WordPress address' => [TemplateManifestFixture::wordPress(['wordpress' => ['home' => 'javascript:alert(1)']]), 'wordpress.home'];
        yield 'a WordPress path' => [TemplateManifestFixture::wordPress(['wordpress' => ['install_path' => '../../etc']]), 'wordpress.install_path'];
        yield 'a WooCommerce version' => [TemplateManifestFixture::wordPress(['wordpress' => ['woocommerce' => ['version' => '1;rm']]]), 'woocommerce.version'];
    }

    public function test_a_manifest_that_is_not_an_object_or_too_large_is_refused(): void
    {
        foreach (['[]', 'null', '"x"', str_repeat(' ', TemplateManifest::MAX_BYTES + 1)] as $json) {
            try {
                TemplateManifest::parse($json);
                $this->fail('Accepted '.substr($json, 0, 10));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
