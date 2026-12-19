<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * passwd.client is `host:username:password` and Exim takes the username up to the first colon: `u:ser` was stored and
 * returned whole, while Exim logged in as `u` with the password `ser`.
 */
class EximUsernameColonTest extends TestCase
{
    use InMemoryDatabase;

    private const SAVED = '{"smarthost_provider":"smtp","smtp_host":"smtp.example.com","smtp_port":"587"}';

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

    public function test_a_username_with_a_colon_is_refused(): void
    {
        $relays = [
            'smtp_username' => ['smarthost_provider' => 'smtp', 'smtp_host' => 'mail.example.com', 'smtp_port' => '587', 'smtp_password' => 'secret'],
            'mailchannels_username' => ['smarthost_provider' => 'mailchannels', 'mailchannels_password' => 'secret'],
            'amazon_ses_smtp_username' => ['smarthost_provider' => 'amazon_ses', 'amazon_ses_smtp_endpoint' => 'email-smtp.eu-west-1.amazonaws.com',
                'amazon_ses_starttls_port' => '587', 'amazon_ses_smtp_password' => 'secret'],
        ];
        foreach ($relays as $field => $relay) {
            $this->putJson('/api/system/exim-config', [...$relay, $field => 'u:ser'])
                ->assertStatus(422)
                ->assertJsonValidationErrors([$field]);
            $this->postJson('/api/system/exim-send-test-email', ['email' => 'ops@example.test', 'config' => [...$relay, $field => 'u:ser']])
                ->assertStatus(422)
                ->assertJsonValidationErrors(["config.{$field}"]);
        }

        $this->assertSame(self::SAVED, Setting::get('exim'));
    }
}
