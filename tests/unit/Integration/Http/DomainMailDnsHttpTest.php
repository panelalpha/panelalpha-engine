<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\TrimStrings;
use App\Models\Domain as DomainModel;
use App\Models\Setting;
use App\Models\User;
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

    /** The relay lets a project send as an alias, and a receiver looks SPF up on the alias itself, not on its domain. */
    public function test_an_alias_of_a_domain_of_the_project_answers_its_own_records(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::public(10), 'default_ipv6' => null, 'exim' => null]);
        $alice = User::query()->where('username', 'alice')->firstOrFail();
        $this->withAliases($alice->domains()->firstOrFail(), ['www.shop.example.test']);
        $this->withAliases($this->makeMainDomain($alice, 'addon.example.test'), ['Brand.Example.Test']);

        foreach (['www.shop.example.test' => 'www.shop.example.test', 'brand.example.test.' => 'brand.example.test'] as $asked => $sending) {
            $data = $this->getJson("/api/projects/alice/domains/{$asked}/mail-dns")->assertOk()->json('data');

            $this->assertSame($sending, $data['sending_domain']);
            $this->assertSame('spf', $data['records'][0]['type']);
            $this->assertSame($sending, $data['records'][0]['host']);
            $this->assertSame('v=spf1 ip4:'.TestNetwork::public(10).' ~all', $data['records'][0]['expected']);
        }
    }

    public function test_an_alias_of_another_projects_domain_is_not_found(): void
    {
        $bob = $this->makeUser('bob', [], 'bob.example.test');
        $this->withAliases($this->makeMainDomain($bob, 'bob.example.test'), ['www.bob.example.test']);

        $this->getJson('/api/projects/alice/domains/www.bob.example.test/mail-dns')
            ->assertNotFound()
            ->assertJsonPath('message', 'Domain not found');
        $this->getJson('/api/projects/bob/domains/www.bob.example.test/mail-dns')->assertOk();
    }

    /** @param list<string> $aliases */
    private function withAliases(DomainModel $domain, array $aliases): void
    {
        $domain->details = [...(array) $domain->details, 'aliases' => $aliases];
        $domain->save();
    }

    /** `check[]=1` read as "not checked" while every other bad input here is a 422. */
    public function test_a_check_that_is_not_a_single_value_is_refused(): void
    {
        $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?check[]=1')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'check_boolean');
    }

    /** `check=maybe` answered the records unchecked, while the MCP tool refuses the same value. */
    public function test_a_check_that_is_not_true_or_false_is_refused(): void
    {
        foreach (['maybe', '2', 'yes please'] as $value) {
            $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?check='.urlencode($value))
                ->assertUnprocessable()
                ->assertJsonPath('problems.0.code', 'check_boolean');
        }
    }

    /** Guard: the spellings of "no" still answer the records unchecked. */
    public function test_a_check_that_says_no_answers_unchecked_records(): void
    {
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::public(10), 'default_ipv6' => null, 'exim' => null]);

        foreach (['0', 'false', ''] as $value) {
            $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?check='.$value)
                ->assertOk()
                ->assertJsonPath('data.checked', false);
        }
    }

    /** As MCP sends it: no TrimStrings to take the newline off first. */
    public function test_a_selector_with_a_trailing_newline_is_refused(): void
    {
        $this->withoutMiddleware(TrimStrings::class);

        $this->getJson('/api/projects/alice/domains/shop.example.test/mail-dns?dkim_selector=s1%0A')
            ->assertUnprocessable()->assertJsonValidationErrors('dkim_selector');
    }
}
