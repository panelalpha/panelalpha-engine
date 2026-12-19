<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** `check` was validated in the query, then read from the merged input, so a JSON body on the GET decided it. */
class DomainMailDnsCheckQueryTest extends TestCase
{
    use InMemoryDatabase;

    private const URI = '/api/projects/alice/domains/shop.example.test/mail-dns';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeMainDomain($this->makeUser('alice', [], 'shop.example.test'), 'shop.example.test');
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::public(10), 'default_ipv6' => null, 'exim' => null]);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_check_in_the_body_is_ignored(): void
    {
        foreach ([true, 'garbage', ['1']] as $body) {
            $this->json('GET', self::URI, ['check' => $body])
                ->assertOk()
                ->assertJsonPath('data.checked', false);
        }
    }

    public function test_the_query_wins_over_the_body(): void
    {
        $this->json('GET', self::URI.'?check=0', ['check' => true])
            ->assertOk()
            ->assertJsonPath('data.checked', false);
        $this->json('GET', self::URI.'?check=maybe', ['check' => false])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'check_boolean');
    }
}
