<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Domains\CopyDomain;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\Restore\LiveProjectSource;
use App\Models\User;
use App\System;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use App\System\Project\SiteProtectionCopy;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\StoredManifestFixture;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A staging copy, and a project restored from a backup, of a password-protected or IP-restricted project take its site
 * password (as its hash) and its IP rules with the files and the .htaccess.
 */
class SiteProtectionCopyTest extends TestCase
{
    use InMemoryDatabase;

    private const HASH = '$2y$10$abcdefghijklmnopqrstuuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        LocalRoot::answerLocally();
        HostMemoryProbe::fake(new HostMemory(24346));
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_staging_copy_keeps_the_site_password_and_the_ip_rules(): void
    {
        $source = $this->stagingSource($this->protection());
        $domain = CopyDomain::forStaging($source->domain, 'staging.shop.example.test');
        $this->assertNotNull($domain);

        $copy = $source->makePendingStaging('shopstg', $domain, 'artisan')->fresh();
        $this->assertNotNull($copy);

        $this->assertTrue(SitePasswordProtection::isEnabled($copy));
        $this->assertSame(self::HASH, SitePasswordProtection::passwordHash($copy));
        $this->assertSame('editor', SitePasswordProtection::username($copy));
        $this->assertSame([TestNetwork::public(9)], array_column(SiteIpAccess::rules($copy), 'address'));
    }

    public function test_a_staging_copy_of_an_open_project_stays_open(): void
    {
        $source = $this->stagingSource([]);
        $domain = CopyDomain::forStaging($source->domain, 'staging.shop.example.test');
        $this->assertNotNull($domain);

        $copy = $source->makePendingStaging('shopstg', $domain, 'artisan')->fresh();
        $this->assertNotNull($copy);

        $this->assertFalse(SitePasswordProtection::isEnabled($copy));
        $this->assertSame([], SiteIpAccess::rules($copy));
    }

    public function test_a_restore_from_a_backup_takes_the_gate_its_manifest_recorded(): void
    {
        $shop = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $manifest = StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::backup(['access' => [
            'site_password' => ['enabled' => true, 'hash' => self::HASH, 'version' => 3, 'username' => null],
            'ip_access' => [$this->rule()],
        ]])));

        $details = (new LiveProjectSource(new System, $shop, $manifest))->siteProtection();

        $this->assertSame([
            SitePasswordProtection::DETAIL_ENABLED => true,
            SitePasswordProtection::DETAIL_HASH => self::HASH,
            SitePasswordProtection::DETAIL_VERSION => 3,
            SiteIpAccess::DETAIL => [$this->rule()],
        ], $details);
    }

    public function test_a_restore_without_a_manifest_takes_the_projects_gate_as_it_is_now(): void
    {
        $shop = $this->makeUser('shop', ['template' => 'default', 'mysql_prefix' => 'shop_'] + $this->protection(), 'shop.example.test');

        $details = (new LiveProjectSource(new System, $shop))->siteProtection();

        $this->assertSame(self::HASH, $details[SitePasswordProtection::DETAIL_HASH] ?? null);
        $this->assertSame([TestNetwork::public(9)], array_column($details[SiteIpAccess::DETAIL] ?? [], 'address'));
    }

    public function test_the_new_project_of_a_restore_is_given_the_gate_before_it_is_published(): void
    {
        $source = (string) file_get_contents(app_path('Lib/Project/ProjectRestore.php'));
        $create = substr($source, (int) strpos($source, 'public function createTarget('));
        $create = substr($create, 0, (int) strpos($create, "\n    }\n"));

        $this->assertMatchesRegularExpression('/applyDeploySnapshot\(.*\R\s*\$target->setDetails\(\$source->siteProtection\(\)\);/', $create);
    }

    public function test_a_disabled_password_a_sealed_hash_and_an_unusable_rule_are_left_out(): void
    {
        $this->assertSame([], SiteProtectionCopy::fromManifestAccess([
            'site_password' => ['enabled' => false, 'hash' => self::HASH],
            'ip_access' => [['id' => 'r1', 'action' => 'allow', 'address' => 'not-an-address']],
        ]));
        $this->assertSame([], SiteProtectionCopy::fromManifestAccess([
            'site_password' => ['enabled' => true, 'hash' => ['encrypted' => true]],
        ]));
        $this->assertSame([], SiteProtectionCopy::fromDetails([SitePasswordProtection::DETAIL_HASH => self::HASH]));
    }

    /** @param  array<string, mixed>  $details */
    private function stagingSource(array $details): User
    {
        $source = $this->makeUser('shop', ['template' => 'default'] + $details, 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');

        return $source;
    }

    /** @return array<string, mixed> */
    private function protection(): array
    {
        return [
            SitePasswordProtection::DETAIL_ENABLED => true,
            SitePasswordProtection::DETAIL_HASH => self::HASH,
            SitePasswordProtection::DETAIL_VERSION => 2,
            SitePasswordProtection::DETAIL_USERNAME => 'editor',
            SiteIpAccess::DETAIL => [$this->rule()],
        ];
    }

    /** @return array{id: string, action: string, address: string, note: ?string, created_at: string} */
    private function rule(): array
    {
        return ['id' => 'rule-1', 'action' => 'deny', 'address' => TestNetwork::public(9), 'note' => null, 'created_at' => '2026-12-13T03:30:00Z'];
    }
}
