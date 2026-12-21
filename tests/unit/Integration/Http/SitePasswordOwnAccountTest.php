<?php

namespace Tests\Integration\Http;

use App\Models\User;
use App\System\Project\SitePasswordOwnAccount;
use App\System\Project\SitePasswordProtection;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The site-password jail bans every account's guesses now; only a failure from the project's own account, which a
 * tunnel's cloudflared sends for every visitor, is marked for sites-http to keep out of the jail's log.
 */
class SitePasswordOwnAccountTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Cache::flush();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->makeUser('shop', [
            SitePasswordProtection::DETAIL_ENABLED => true,
            SitePasswordProtection::DETAIL_HASH => password_hash('open-sesame', PASSWORD_BCRYPT),
            SitePasswordProtection::DETAIL_VERSION => 1,
        ]);
        $this->broker = new ScriptedBroker;
        $this->broker->answer('docker.containerNetworks', (string) json_encode([
            'pash-tenants' => ['IPAddress' => TestNetwork::container(5), 'IPPrefixLen' => 16],
        ]));
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_a_wrong_basic_password_is_marked_only_from_the_projects_own_account(): void
    {
        $wrong = ['Authorization' => 'Basic '.base64_encode('x:wrong')];

        $this->get('/api/internal/site-password/shop/check', $wrong + ['X-Real-IP' => TestNetwork::container(5)])
            ->assertUnauthorized()
            ->assertHeader(SitePasswordOwnAccount::HEADER, '1');
        $this->get('/api/internal/site-password/shop/check', $wrong + ['X-Real-IP' => TestNetwork::container(6)])
            ->assertUnauthorized()
            ->assertHeaderMissing(SitePasswordOwnAccount::HEADER);
    }

    public function test_a_wrong_form_password_is_marked_only_from_the_projects_own_account(): void
    {
        $this->post('/api/internal/site-password/shop/login', ['password' => 'wrong'], ['X-Real-IP' => TestNetwork::container(5)])
            ->assertUnauthorized()
            ->assertHeader(SitePasswordOwnAccount::HEADER, '1');
        $this->post('/api/internal/site-password/shop/login', ['password' => 'wrong'], ['X-Real-IP' => TestNetwork::container(6)])
            ->assertUnauthorized()
            ->assertHeaderMissing(SitePasswordOwnAccount::HEADER);
    }

    public function test_a_request_without_a_password_does_not_ask_where_the_account_is(): void
    {
        $this->get('/api/internal/site-password/shop/check', ['X-Real-IP' => TestNetwork::container(5)])
            ->assertUnauthorized()
            ->assertHeaderMissing(SitePasswordOwnAccount::HEADER);

        $this->assertSame([], $this->broker->actions());
    }
}
