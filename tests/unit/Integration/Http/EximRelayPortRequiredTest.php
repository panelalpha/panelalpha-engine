<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The smarthost route is always `<host>::<port>`: an smtp or SES relay without a port gave Exim `host::` and every message deferred. */
class EximRelayPortRequiredTest extends TestCase
{
    use InMemoryDatabase;

    private const SAVED = '{"smarthost_provider":""}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::set('exim', self::SAVED);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_smtp_relay_without_a_port_is_refused(): void
    {
        foreach ([[], ['smtp_port' => null], ['smtp_port' => '']] as $port) {
            $relay = ['smarthost_provider' => 'smtp', 'smtp_host' => 'relay.example.com', 'smtp_implicit_tls' => false, ...$port];
            $this->putJson('/api/system/exim-config', $relay)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['smtp_port']);
            $this->postJson('/api/system/exim-send-test-email', ['email' => 'ops@example.test', 'config' => $relay])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['config.smtp_port']);
        }

        $this->assertSame(self::SAVED, Setting::get('exim'));
    }

    public function test_an_amazon_ses_relay_without_its_port_is_refused(): void
    {
        $relay = ['smarthost_provider' => 'amazon_ses', 'amazon_ses_smtp_endpoint' => 'email-smtp.eu-west-1.amazonaws.com',
            'amazon_ses_smtp_username' => 'AKIA', 'amazon_ses_smtp_password' => 'secret'];

        $this->putJson('/api/system/exim-config', $relay)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amazon_ses_starttls_port']);
        $this->postJson('/api/system/exim-send-test-email', ['email' => 'ops@example.test', 'config' => $relay])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.amazon_ses_starttls_port']);
        $this->assertSame(self::SAVED, Setting::get('exim'));
    }

    /** Clearing the port of the relay in use is refused the same way. */
    public function test_clearing_the_port_of_the_relay_in_use_is_refused(): void
    {
        Setting::set('exim', '{"smarthost_provider":"smtp","smtp_host":"relay.example.com","smtp_port":"587"}');

        $this->putJson('/api/system/exim-config', ['smtp_port' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['smtp_port']);
    }
}
