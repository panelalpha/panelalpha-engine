<?php

namespace Tests\Integration\Models;

use App\Lib\Domains\CopyDomain;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Models\User;
use App\System\Project\FileLogins;
use App\System\Project\MaintenanceMode;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use Carbon\CarbonImmutable;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A clone or a staging copy is at least as closed as its source (site password, IP rules, maintenance window, file
 * logins off) from the row its first vhost is written from, and its main domain runs the source's PHP version.
 */
class CopyKeepsSourceSettingsTest extends TestCase
{
    use InMemoryDatabase;

    private const HASH = '$2y$10$abcdefghijklmnopqrstuuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        HostMemoryProbe::fake(new HostMemory(24346));
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_a_clone_keeps_the_site_password_and_the_ip_rules(): void
    {
        $clone = $this->clone($this->source($this->protection()));

        $this->assertTrue(SitePasswordProtection::isEnabled($clone));
        $this->assertSame(self::HASH, SitePasswordProtection::passwordHash($clone));
        $this->assertSame('editor', SitePasswordProtection::username($clone));
        $this->assertSame([TestNetwork::public(9)], array_column(SiteIpAccess::rules($clone), 'address'));
    }

    public function test_a_clone_and_a_staging_copy_keep_a_running_maintenance_window(): void
    {
        CarbonImmutable::setTestNow('2026-12-18T05:00:00Z');
        $source = $this->source($this->maintenance('2026-12-18T09:00:00+00:00'));

        foreach ([$this->clone($source), $this->staging($source)] as $copy) {
            $state = MaintenanceMode::config($copy);
            $this->assertTrue($state['enabled'], $copy->username);
            $this->assertSame('<p>Back soon</p>', $state['page_html']);
            $this->assertSame(600, $state['retry_after_seconds']);
            $this->assertSame([TestNetwork::public(7)], $state['bypass_ips']);
            $this->assertSame('2026-12-18T09:00:00+00:00', $state['ends_at']);
            // The source's bypass cookie is signed for the source, so the copy gets a window and a cookie of its own.
            $this->assertNotNull(MaintenanceMode::cookieValue($copy));
            $this->assertNotSame(MaintenanceMode::cookieValue($source), MaintenanceMode::cookieValue($copy));
        }
    }

    /** The expiry job would end it on the source at its next run; a copy made meanwhile starts open. */
    public function test_a_window_whose_end_has_passed_is_not_carried_over(): void
    {
        CarbonImmutable::setTestNow('2026-12-18T05:00:00Z');
        $source = $this->source($this->maintenance('2026-12-18T04:59:00+00:00'));

        $this->assertFalse(MaintenanceMode::isEnabled($this->clone($source)));
    }

    public function test_a_clone_and_a_staging_copy_keep_the_file_logins_off(): void
    {
        $source = $this->source([FileLogins::DETAIL => FileLogins::OFF]);

        $this->assertTrue(FileLogins::switchedOff($this->clone($source)));
        $this->assertTrue(FileLogins::switchedOff($this->staging($source)));
    }

    public function test_a_copy_of_an_open_project_stays_open(): void
    {
        $source = $this->source([]);

        foreach ([$this->clone($source), $this->staging($source)] as $copy) {
            $this->assertFalse(SitePasswordProtection::isEnabled($copy));
            $this->assertSame([], SiteIpAccess::rules($copy));
            $this->assertFalse(MaintenanceMode::isEnabled($copy));
            $this->assertFalse(FileLogins::switchedOff($copy));
        }
    }

    public function test_a_clone_and_a_staging_copy_take_the_php_version_of_the_source_domain(): void
    {
        $source = $this->source([], '8.3');

        $this->assertSame('8.3', $this->clone($source)->getMainDomain()?->getDetails()['php_version'] ?? null);
        $this->assertSame('8.3', $this->staging($source)->getMainDomain()?->getDetails()['php_version'] ?? null);
    }

    /** No version stored means the host default, which the copy then follows as its source does. */
    public function test_a_source_on_the_host_default_gives_the_copy_no_version_of_its_own(): void
    {
        $clone = $this->clone($this->source([]));

        $this->assertArrayNotHasKey('php_version', $clone->getMainDomain()?->getDetails() ?? []);
    }

    /** A push copies the deploy snapshot and nothing else of the details, so it cannot hand the target the copy's gate. */
    public function test_a_push_carries_none_of_the_access_settings(): void
    {
        $snapshot = User::copiedDeploySnapshot([
            ...$this->protection(),
            ...$this->maintenance(null),
            FileLogins::DETAIL => FileLogins::OFF,
            'deploy_strategy' => 'php',
        ]);

        $this->assertSame(['deploy_strategy' => 'php'], $snapshot);
    }

    /** @param  array<string, mixed>  $details */
    private function source(array $details, ?string $phpVersion = null): User
    {
        $source = $this->makeUser('shop', ['template' => 'default', 'mysql_prefix' => 'shop_'] + $details, 'shop.example.test');
        $domain = $this->makeMainDomain($source, 'shop.example.test');
        if ($phpVersion !== null) {
            $domain->setPhpVersion($phpVersion);
            $domain->save();
        }

        return $source;
    }

    private function clone(User $source): User
    {
        $domain = CopyDomain::forClone($source->domain, 'clone.shop.example.test');
        $this->assertNotNull($domain);
        $copy = $source->makeClone('shopclone', $domain);

        return $copy->fresh() ?? $copy;
    }

    private function staging(User $source): User
    {
        $domain = CopyDomain::forStaging($source->domain, 'staging.shop.example.test');
        $this->assertNotNull($domain);
        $copy = $source->makePendingStaging('shopstg', $domain, 'artisan');

        return $copy->fresh() ?? $copy;
    }

    /** @return array<string, mixed> */
    private function protection(): array
    {
        return [
            SitePasswordProtection::DETAIL_ENABLED => true,
            SitePasswordProtection::DETAIL_HASH => self::HASH,
            SitePasswordProtection::DETAIL_VERSION => 2,
            SitePasswordProtection::DETAIL_USERNAME => 'editor',
            SiteIpAccess::DETAIL => [['id' => 'rule-1', 'action' => 'deny', 'address' => TestNetwork::public(9), 'note' => null, 'created_at' => '2026-12-13T03:30:00Z']],
        ];
    }

    /** @return array<string, mixed> */
    private function maintenance(?string $endsAt): array
    {
        return [
            'maintenance_enabled' => true,
            'maintenance_page_html' => '<p>Back soon</p>',
            'maintenance_retry_after' => 600,
            'maintenance_bypass_ips' => [TestNetwork::public(7)],
            'maintenance_bypass_version' => 3,
            'maintenance_started_at' => '2026-12-17T20:00:00+00:00',
            'maintenance_ends_at' => $endsAt,
        ];
    }
}
