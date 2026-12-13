<?php

namespace Tests\Integration\Http;

use App\Http\Requests\ProjectMaintenanceUpdateRequest;
use App\System\Project\MaintenanceMode;
use Illuminate\Support\Facades\Validator;
use Tests\Support\TestNetwork;
use Tests\TestCase;

class ProjectMaintenanceUpdateRequestTest extends TestCase
{
    private function rules(): array
    {
        return (new ProjectMaintenanceUpdateRequest)->rules();
    }

    private function fails(array $data): bool
    {
        return Validator::make($data, $this->rules())->fails();
    }

    public function test_an_empty_body_and_a_full_valid_body_pass(): void
    {
        $this->assertFalse($this->fails([]));
        $this->assertFalse($this->fails([
            'enabled' => true,
            'page_html' => '<h1>Back soon</h1>',
            'retry_after_seconds' => 1800,
            'bypass_ips' => [TestNetwork::DOCUMENTATION_3, TestNetwork::PRIVATE_10_CIDR, '2001:db8::/32'],
            'ends_at' => now()->addHour()->toIso8601String(),
            'rotate_bypass_token' => false,
        ]));
    }

    public function test_a_range_that_admits_everyone_or_an_invalid_address_fails(): void
    {
        foreach ([TestNetwork::ANY_CIDR, '::/0', 'not-an-address', TestNetwork::PRIVATE_10.'/33'] as $ip) {
            $this->assertTrue($this->fails(['bypass_ips' => [$ip]]), $ip);
        }
    }

    /** Each entry is written into a `geo` block, so nothing but the address may get through. */
    public function test_a_bypass_entry_that_carries_nginx_syntax_fails(): void
    {
        $entries = [TestNetwork::DOCUMENTATION_3.';', TestNetwork::DOCUMENTATION_3." 1;\n}", TestNetwork::DOCUMENTATION_3.'/', TestNetwork::DOCUMENTATION_3.'/24 1', 'fe80::1%eth0', 'default', '', 4, [TestNetwork::DOCUMENTATION_3]];
        foreach ($entries as $entry) {
            $this->assertTrue($this->fails(['bypass_ips' => [$entry]]), json_encode($entry));
        }
    }

    public function test_the_bypass_list_is_capped(): void
    {
        $ips = array_map(static fn (int $i): string => '10.0.'.intdiv($i, 256).'.'.($i % 256), range(1, MaintenanceMode::MAX_BYPASS_IPS + 1));

        $this->assertTrue($this->fails(['bypass_ips' => $ips]));
        $this->assertFalse($this->fails(['bypass_ips' => array_slice($ips, 0, MaintenanceMode::MAX_BYPASS_IPS)]));
        $this->assertTrue($this->fails(['bypass_ips' => null]));
    }

    public function test_an_oversize_page_fails(): void
    {
        $this->assertTrue($this->fails([
            'page_html' => str_repeat('a', MaintenanceMode::MAX_PAGE_BYTES + 1),
        ]));
        $this->assertTrue($this->fails([
            'page_html' => str_repeat('é', intdiv(MaintenanceMode::MAX_PAGE_BYTES, 2) + 1),
        ]));
    }

    public function test_retry_after_must_stay_in_range(): void
    {
        $this->assertTrue($this->fails(['retry_after_seconds' => MaintenanceMode::MIN_RETRY_AFTER - 1]));
        $this->assertTrue($this->fails(['retry_after_seconds' => MaintenanceMode::MAX_RETRY_AFTER + 1]));
        $this->assertFalse($this->fails(['retry_after_seconds' => MaintenanceMode::MIN_RETRY_AFTER]));
    }

    public function test_ends_at_must_be_in_the_future(): void
    {
        $this->assertTrue($this->fails(['ends_at' => now()->subMinute()->toIso8601String()]));
        $this->assertFalse($this->fails(['ends_at' => now()->addMinute()->toIso8601String()]));
        $this->assertFalse($this->fails(['ends_at' => null]));
    }
}
