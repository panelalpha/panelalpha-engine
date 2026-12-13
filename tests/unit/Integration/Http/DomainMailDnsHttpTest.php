<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\TrimStrings;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** `GET /projects/{project}/domains/{domain}/mail-dns` without a lookup: what to publish, and where. */
class DomainMailDnsHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeMainDomain($this->makeUser('alice', [], 'shop.example.test'), 'shop.example.test');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_direct_sending_lists_the_records_for_the_domain_itself(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::public(10), 'default_ipv6' => null, 'exim' => null]);

        $data = $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns')->assertOk()->json('data');

        $this->assertSame('shop.example.test', $data['sending_domain']);
        $this->assertSame('direct', $data['relay']);
        $this->assertFalse($data['checked']);
        $this->assertSame(['spf', 'dkim', 'dmarc', 'mx'], array_column($data['records'], 'type'));
        $this->assertSame('v=spf1 ip4:'.TestNetwork::public(10).' ~all', $data['records'][0]['expected']);
        $this->assertArrayNotHasKey('status', $data['records'][0]);
    }

    /** A configured sender domain does not move a project's own records: the relay keeps the domain it serves. */
    public function test_a_configured_sender_domain_leaves_the_records_with_the_domain(): void
    {
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::public(10),
            'exim' => json_encode(['smarthost_provider' => 'sendgrid', 'sender_domain' => 'mail.host.example']),
        ]);

        $data = $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?dkim_selector=s1')->assertOk()->json('data');

        $this->assertSame('shop.example.test', $data['sending_domain']);
        $this->assertSame('sendgrid', $data['relay']);
        $this->assertSame('v=spf1 include:sendgrid.net ~all', $data['records'][0]['expected']);
        $this->assertSame('s1._domainkey.shop.example.test', $data['records'][1]['host']);
    }

    public function test_an_unknown_domain_or_a_bad_selector_is_refused(): void
    {
        $this->getJson('/api/projects/alice/domains/other.example.test/mail-dns')->assertNotFound();
        $this->getJson('/api/projects/nobody/domains/shop.example.test/mail-dns')->assertNotFound();
        $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?dkim_selector=a%20b')
            ->assertUnprocessable()->assertJsonValidationErrors('dkim_selector');
    }

    /** `check[]=1` read as "not checked" while every other bad input here is a 422. */
    public function test_a_check_that_is_not_a_single_value_is_refused(): void
    {
        $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?check[]=1')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'check_boolean');
    }

    /** As MCP sends it: no TrimStrings to take the newline off first. */
    public function test_a_selector_with_a_trailing_newline_is_refused(): void
    {
        $this->withoutMiddleware(TrimStrings::class);

        $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?dkim_selector=s1%0A')
            ->assertUnprocessable()->assertJsonValidationErrors('dkim_selector');
    }
}
