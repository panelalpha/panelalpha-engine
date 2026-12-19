<?php

namespace Tests\Integration\Http;

use App\Http\Controllers\SystemController;
use App\Http\Middleware\Authenticate;
use App\Http\Requests\EximTestEmailSendRequest;
use App\Lib\Mail\MailDnsRecords;
use App\Mcp\Tools\Api\System\SystemEximConfigSetTool;
use App\Mcp\Tools\Api\System\SystemTestEmailSendTool;
use App\Models\Setting;
use App\Rules\EximSecret;
use App\System\Services\Exim;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Request as McpRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The Exim config both exim endpoints save and apply. Hosts, ports and the
 * sender domain go through update-exim4.conf's sed, so anything else is
 * refused before the config is saved, and nothing here reaches the mail
 * container. Valid values are sent beside one bad field: they must not be
 * among the errors.
 */
class EximConfigInputTest extends TestCase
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

    /** @return array<string, array{string, string}> */
    public static function badValues(): array
    {
        return [
            // Ends update-exim4.conf's `s|...|...|`.
            'host with a pipe' => ['smtp_host', 'smtp.example.com| cat /etc/passwd'],
            // update-exim4.conf's list separator: a second smarthost.
            'host with a semicolon' => ['smtp_host', 'smtp.example.com; rm -rf /'],
            'host with command substitution' => ['smtp_host', 'smtp.example.com$(whoami)'],
            'host with backticks' => ['smtp_host', 'smtp.example.com`whoami`'],
            'host with a newline' => ['smtp_host', "smtp.example.com\n/bin/sh"],
            // Joined as <host>::<port>: the port goes in smtp_port.
            'host with a port' => ['smtp_host', 'smtp.example.com:587'],
            'port with a pipe' => ['smtp_port', '587|x'],
            'port that is a word' => ['smtp_port', 'submission'],
            'port 0' => ['smtp_port', '0'],
            'port above 65535' => ['smtp_port', '65536'],
            'SES endpoint with a pipe' => ['amazon_ses_smtp_endpoint', 'email-smtp.eu-west-1.amazonaws.com|x'],
            'SES port with a slash' => ['amazon_ses_starttls_port', '587/x'],
            'sender domain with a pipe' => ['sender_domain', 'example.com|x'],
            'sender domain with a space' => ['sender_domain', 'example.com rm'],
            // Senders are rewritten to `<local>_at_<domain>@<sender_domain>`.
            'sender domain that is an IPv4 address' => ['sender_domain', TestNetwork::public3(10)],
            'sender domain that is an IPv6 address' => ['sender_domain', '2001:db8::1'],
            // passwd.client is written verbatim; a line break there would
            // start a second `*:user:pass` entry.
            'smtp_password with a newline' => ['smtp_password', "secret\n*:evil:evil"],
            'smtp_username with a newline' => ['smtp_username', "user\n*:evil:evil"],
            'sendgrid token with a newline' => ['sendgrid_api_token', "sg-token\nx"],
            'smtp_password with a null byte' => ['smtp_password', "secret\0x"],
            'a misspelt smarthost provider' => ['smarthost_provider', 'sendgird'],
            // Exim connects from the host's network, and a test answered with what the peer said: a port scanner.
            'relay on loopback' => ['smtp_host', TestNetwork::LOOPBACK],
            'relay named localhost' => ['smtp_host', 'localhost'],
            'relay on the metadata address' => ['smtp_host', TestNetwork::METADATA],
            'relay on the unspecified address' => ['smtp_host', TestNetwork::ANY],
            'relay on IPv6 loopback' => ['smtp_host', '::1'],
            'relay on an IPv4-mapped loopback' => ['smtp_host', '::ffff:'.TestNetwork::LOOPBACK],
            'SES endpoint on link-local' => ['amazon_ses_smtp_endpoint', TestNetwork::METADATA],
            'port of the engine API' => ['smtp_port', '2011'],
            'port of SSH' => ['smtp_port', '22'],
            'SES port of the engine API' => ['amazon_ses_starttls_port', '2011'],
        ];
    }

    /**
     * `&`, `<`, `>`, `"` and `'` are ordinary characters in a secret and must
     * be accepted. The rule only refuses line breaks and NUL,
     * which would inject a second passwd.client entry.
     */
    public function test_a_password_with_html_specials_passes_the_secret_rule(): void
    {
        foreach (["p&ss'1<>\"x", 'a&b', 'a<b>c', "a'b\"c", 'plain-secret'] as $value) {
            $validator = Validator::make(
                ['smtp_password' => $value],
                ['smtp_password' => ['string', 'nullable', new EximSecret]],
            );

            $this->assertFalse(
                $validator->fails(),
                'refused '.json_encode($value).': '.json_encode($validator->errors()->all()),
            );
        }
    }

    #[DataProvider('badValues')]
    public function test_the_config_refuses_it_before_saving_anything(string $field, string $value): void
    {
        $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'smtp', $field => $value])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field]);

        $this->assertSame(self::SAVED, $this->saved());
    }

    #[DataProvider('badValues')]
    public function test_the_test_email_refuses_it_before_saving_anything(string $field, string $value): void
    {
        $this->postJson('/api/system/exim-send-test-email', [
            'email' => 'ops@example.test',
            'config' => ['smarthost_provider' => 'smtp', $field => $value],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(["config.{$field}"]);

        $this->assertSame(self::SAVED, $this->saved());
    }

    public function test_a_field_that_is_not_a_mail_setting_is_refused_before_saving_anything(): void
    {
        $errors = $this->postJson('/api/system/exim-send-test-email', [
            'email' => 'ops@example.test',
            'config' => ['provider' => 'smtp', 'host' => 'relay.example.com', 'port' => 1025],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.provider', 'config.host', 'config.port'])
            ->json('errors');
        $this->assertSame(['The config.host field is not accepted here.'], $errors['config.host']);

        $this->postJson('/api/system/exim-send-test-email', ['email' => 'ops@example.test', 'confg' => ['smtp_host' => 'relay.example.com']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confg']);

        $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'smtp', 'smtp_hostname' => 'relay.example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['smtp_hostname']);

        $this->assertSame(self::SAVED, $this->saved());
    }

    /** @return array<string, array{mixed}> */
    public static function configsThatAreNotObjects(): array
    {
        return [
            'list' => [[['smtp_host' => 'smtp.example.com']]],
            'string' => ['smtp_host=smtp.example.com'],
            'number' => [5],
            'boolean' => [true],
        ];
    }

    /** A `config` of another shape must not be dropped: the stored settings would be tested and answered as if it had been sent. */
    #[DataProvider('configsThatAreNotObjects')]
    public function test_a_test_email_config_that_is_not_an_object_is_refused(mixed $config): void
    {
        $validator = Validator::make(
            ['email' => 'ops@example.test', 'config' => $config],
            (new EximTestEmailSendRequest)->rules(),
        );

        $this->assertTrue($validator->fails(), json_encode($config).' passed');
        $this->assertArrayHasKey('config', $validator->errors()->toArray());
    }

    public function test_a_test_email_config_that_is_an_object_empty_or_left_out_passes(): void
    {
        foreach ([['smarthost_provider' => 'smtp', 'smtp_host' => 'smtp.example.com'], [], null] as $config) {
            $validator = Validator::make(
                ['email' => 'ops@example.test', 'config' => $config],
                (new EximTestEmailSendRequest)->rules(),
            );

            $this->assertFalse($validator->fails(), json_encode($config).': '.json_encode($validator->errors()->all()));
        }
    }

    public function test_the_fields_of_a_mail_setting_pass_with_clear_secrets_and_the_read_flags(): void
    {
        $errors = $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'smtp', 'smtp_host' => 'relay.example.com', 'clear_secrets' => ['smtp_password'], 'smtp_password_set' => true, 'smtp_implicit_tls' => 'not a boolean'])
            ->assertStatus(422)
            ->json('errors');

        $this->assertSame(['smtp_implicit_tls'], array_keys($errors));
    }

    public function test_every_relay_and_direct_sending_is_accepted_as_the_provider(): void
    {
        // What each relay needs to send at all; the stored config already has the smtp host.
        $needs = [
            'sendgrid' => ['sendgrid_api_token' => 'sg-token'],
            'mailchannels' => ['mailchannels_username' => 'acct', 'mailchannels_password' => 'secret'],
            'amazon_ses' => ['amazon_ses_smtp_endpoint' => 'email-smtp.eu-west-1.amazonaws.com', 'amazon_ses_starttls_port' => '587', 'amazon_ses_smtp_username' => 'AKIA', 'amazon_ses_smtp_password' => 'secret'],
        ];
        foreach ([...MailDnsRecords::RELAYS, '', null] as $provider) {
            $errors = $this->putJson('/api/system/exim-config', ['smarthost_provider' => $provider, ...($needs[(string) $provider] ?? []), 'smtp_implicit_tls' => 'not a boolean'])
                ->assertStatus(422)
                ->json('errors');

            $this->assertSame(['smtp_implicit_tls'], array_keys($errors), json_encode($provider));
        }
    }

    public function test_what_an_operator_types_passes(): void
    {
        $valid = [
            'smarthost_provider' => 'smtp',
            'smtp_host' => 'email-smtp.eu-west-1.amazonaws.com',
            'smtp_port' => '587',
            'amazon_ses_smtp_endpoint' => '2001:db8::25',
            'amazon_ses_starttls_port' => '65535',
            'sender_domain' => 'mail.example.com',
        ];
        $overrides = [
            ['smtp_host' => TestNetwork::public3(10), 'smtp_port' => '25'],
            // A relay on the private network is a usual setup.
            ['smtp_host' => TestNetwork::PRIVATE_10, 'smtp_port' => '587'],
            ['smtp_host' => 'mail_relay', 'smtp_port' => '2525'],
            // An absolute name, accepted before: stored without its dot.
            ['smtp_host' => 'smtp.example.com.', 'amazon_ses_smtp_endpoint' => 'email-smtp.eu-west-1.amazonaws.com.', 'sender_domain' => 'mail.example.com.'],
            [],
        ];
        foreach ($overrides as $override) {
            $errors = $this->putJson('/api/system/exim-config', [...$valid, ...$override, 'smtp_implicit_tls' => 'not a boolean'])
                ->assertStatus(422)
                ->json('errors');

            $this->assertSame(['smtp_implicit_tls'], array_keys($errors), json_encode($override));
        }
    }

    /**
     * A relay's fields are used only while it is the provider: sent alone for another one, they
     * were saved with a 200 and mail went out as before.
     */
    public function test_a_relay_field_without_its_provider_is_refused_before_saving_anything(): void
    {
        Setting::set('exim', '{"smarthost_provider":"sendgrid","sendgrid_api_token":"stored-token"}');
        $saved = $this->saved();

        $this->putJson('/api/system/exim-config', ['smtp_host' => 'relay.example.com'])
            ->assertStatus(422)
            ->assertJsonPath('errors.smarthost_provider.0', 'smtp_host is used only with smarthost_provider "smtp", and the provider is "sendgrid": send smarthost_provider "smtp" with it.');
        $this->postJson('/api/system/exim-send-test-email', ['email' => 'ops@example.test', 'config' => ['smtp_host' => 'relay.example.com', 'smtp_port' => '587']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.smarthost_provider']);
        $this->assertSame($saved, $this->saved());

        Setting::set('exim', '{"smarthost_provider":""}');
        $this->putJson('/api/system/exim-config', ['smtp_host' => 'relay.example.com'])
            ->assertStatus(422)
            ->assertJsonPath('errors.smarthost_provider.0', 'smtp_host is used only with smarthost_provider "smtp", and no relay is set (direct sending): send smarthost_provider "smtp" with it.');
    }

    /**
     * `{"smarthost_provider":"smtp"}` with no host anywhere, or SendGrid with no token,
     * was saved and applied with a 200, and every message then waited in the queue ("lookup failed for all hosts in
     * smarthost router", "451 Authentication failed"). The relay's host and credentials are checked against what the
     * save leaves stored.
     */
    public function test_a_relay_without_its_host_or_credentials_is_refused_before_saving_anything(): void
    {
        Setting::set('exim', '{"smarthost_provider":""}');
        $saved = $this->saved();

        $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'smtp'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['smtp_host']);
        $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'sendgrid'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sendgrid_api_token']);
        $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'mailchannels', 'mailchannels_username' => 'acct'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mailchannels_password']);
        $this->postJson('/api/system/exim-send-test-email', ['email' => 'ops@example.test', 'config' => ['smarthost_provider' => 'smtp']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.smtp_host']);
        $this->assertSame($saved, $this->saved());

        // Clearing the stored host of the relay in use is refused the same way.
        Setting::set('exim', self::SAVED);
        $this->putJson('/api/system/exim-config', ['smtp_host' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['smtp_host']);
        $this->assertSame(self::SAVED, $this->saved());
    }

    public function test_a_relay_whose_host_or_credentials_are_sent_or_stored_passes(): void
    {
        Setting::set('exim', '{"smarthost_provider":"sendgrid","sendgrid_api_token":"stored-token"}');
        foreach ([
            ['smarthost_provider' => 'smtp', 'smtp_host' => 'relay.example.com', 'smtp_port' => '587'],
            ['smarthost_provider' => 'sendgrid'],
            ['smarthost_provider' => ''],
        ] as $body) {
            $this->assertOnlyTheUnknownFieldIsRefused($body);
        }
    }

    public function test_a_save_without_relay_settings_is_not_held_to_the_stored_relay(): void
    {
        Setting::set('exim', '{"smarthost_provider":"smtp"}');

        $this->assertOnlyTheUnknownFieldIsRefused(['sender_domain' => 'mail.example.com']);
    }

    /** @param  array<string, string>  $body */
    private function assertOnlyTheUnknownFieldIsRefused(array $body): void
    {
        $errors = $this->putJson('/api/system/exim-config', [...$body, 'nope' => 1])
            ->assertStatus(422)
            ->json('errors');

        $this->assertSame(['nope'], array_keys($errors), json_encode($body));
    }

    public function test_a_relay_field_passes_with_its_provider_sent_or_stored_and_a_cleared_one_passes_alone(): void
    {
        foreach ([
            ['smarthost_provider' => 'smtp', 'smtp_host' => 'relay.example.com'],
            ['smtp_host' => 'relay.example.com', 'smtp_port' => '2525'],
            ['amazon_ses_smtp_password' => null, 'sender_domain' => 'mail.example.com', 'sendgrid_api_token_set' => true],
        ] as $body) {
            $errors = $this->putJson('/api/system/exim-config', [...$body, 'smtp_implicit_tls' => 'not a boolean'])
                ->assertStatus(422)
                ->json('errors');

            $this->assertSame(['smtp_implicit_tls'], array_keys($errors), json_encode($body));
        }
    }

    /**
     * A save merges into the stored config: a field that is not sent keeps its
     * value (a partial PUT keeps the stored mail passwords), while one sent as
     * null clears it.
     */
    public function test_a_save_merges_into_the_stored_config(): void
    {
        Setting::set('exim', json_encode([
            'smarthost_provider' => 'smtp',
            'smtp_host' => 'smtp.example.com',
            'smtp_password' => 'stored-secret',
        ]));

        Setting::updateEximConfig(['smtp_port' => '2525']);

        $config = Setting::getEximConfig();
        $this->assertSame('stored-secret', $config['smtp_password'], 'an unsent password is kept');
        $this->assertSame('smtp.example.com', $config['smtp_host'], 'an unsent host is kept');
        $this->assertSame('2525', $config['smtp_port']);

        Setting::updateEximConfig(['smtp_password' => null]);
        $this->assertSame('', Setting::getEximConfig()['smtp_password'], 'a null clears it');
    }

    /**
     * A credential sent as `vault:<key>` is saved resolved, but answered as the
     * reference: the secret must not land in the caller's transcript.
     */
    public function test_a_save_answers_a_vault_credential_as_the_reference_sent(): void
    {
        $answer = new \ReflectionMethod(SystemController::class, 'eximConfigAnswer');

        $data = $answer->invoke(null, [
            'smarthost_provider' => 'smtp',
            'smtp_username' => 'resolved-user',
            'smtp_password' => null,
            'smtp_password_set' => true,
        ], [
            'smtp_username' => 'plain-user',
            'smtp_password' => 'vault:12',
        ]);

        $this->assertSame(['smarthost_provider' => 'smtp', 'smtp_username' => 'plain-user', 'smtp_password' => 'vault:12', 'smtp_password_set' => true], $data);
        $this->assertStringNotContainsString('resolved-user', (string) json_encode($data));
    }

    /** @return array<string, array{string}> */
    public static function usernameFields(): array
    {
        return [
            'mailchannels_username' => ['mailchannels_username'],
            'amazon_ses_smtp_username' => ['amazon_ses_smtp_username'],
            'smtp_username' => ['smtp_username'],
        ];
    }

    /**
     * A username is not a secret, so it is not taken from the vault: a read of
     * the settings returns it as stored, and a reference would suggest otherwise.
     */
    #[DataProvider('usernameFields')]
    public function test_a_username_sent_as_a_vault_reference_is_refused(string $field): void
    {
        $this->putJson('/api/system/exim-config', [$field => 'vault:mt2eAbCdEfGhIjKlMnOpQrSt'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field])
            ->assertJsonPath("errors.{$field}.0", fn (string $message): bool => str_contains($message, 'not a secret'));

        $this->postJson('/api/system/exim-send-test-email', [
            'email' => 'ops@example.com',
            'config' => [$field => 'vault:mt2eAbCdEfGhIjKlMnOpQrSt'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(["config.{$field}"]);

        $this->assertSame(json_decode(self::SAVED, true), array_filter(Setting::getEximConfig()));
    }

    /** Exim::sendTestEmail() refuses what FILTER_VALIDATE_EMAIL refuses, so the request does too. */
    public function test_a_recipient_the_mail_code_would_refuse_is_a_422(): void
    {
        $this->postJson('/api/system/exim-send-test-email', ['email' => str_repeat('x', 200).'@example.test'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    /** @return array<string, array{string, array<string, mixed>, string, string}> */
    public static function untrimmedOverMcp(): array
    {
        $config = ['smarthost_provider' => 'smtp', 'smtp_host' => 'smtp.example.com', 'smtp_port' => '587'];
        $badPort = ['smtp_port' => 'submission'];
        $badHost = ['smtp_host' => 'smtp.example.com| cat /etc/passwd'];

        return [
            'smtp_port " 587"' => ['config', [...$config, ...$badHost, 'smtp_port' => ' 587'], 'smtp_port', 'smtp_host'],
            'smtp_port "\\n587"' => ['config', [...$config, ...$badHost, 'smtp_port' => "\n587"], 'smtp_port', 'smtp_host'],
            'smtp_port "587\\n"' => ['config', [...$config, ...$badHost, 'smtp_port' => "587\n"], 'smtp_port', 'smtp_host'],
            'smtp_host " smtp.example.com"' => ['config', [...$config, ...$badPort, 'smtp_host' => ' smtp.example.com'], 'smtp_host', 'smtp_port'],
            'smtp_host "smtp.example.com\\n"' => ['config', [...$config, ...$badPort, 'smtp_host' => "smtp.example.com\n"], 'smtp_host', 'smtp_port'],
            'sender_domain "mail.example.com\\n"' => ['config', [...$config, ...$badPort, 'sender_domain' => "mail.example.com\n"], 'sender_domain', 'smtp_port'],
            'test email config.smtp_port "\\n587"' => ['test', ['email' => 'ops@example.test', 'config' => [...$config, ...$badHost, 'smtp_port' => "\n587"]], 'config.smtp_port', 'config.smtp_host'],
            'test email recipient "ops@example.test\\n"' => ['test', ['email' => "ops@example.test\n", 'config' => [...$config, ...$badPort]], 'email', 'config.smtp_port'],
            'test email recipient " ops@example.test"' => ['test', ['email' => ' ops@example.test', 'config' => [...$config, ...$badPort]], 'email', 'config.smtp_port'],
        ];
    }

    /**
     * MCP trims tool arguments as REST's TrimStrings does, so surrounding whitespace is no error. A bad field beside
     * it keeps the call from reaching the mail container.
     *
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('untrimmedOverMcp')]
    public function test_untrimmed_values_from_mcp_are_trimmed_as_rest_trims_them(string $tool, array $arguments, string $trimmed, string $bad): void
    {
        $this->withoutMiddleware();
        $tool = $tool === 'config' ? new SystemEximConfigSetTool : new SystemTestEmailSendTool;

        $result = json_decode((string) $tool->handle(new McpRequest($arguments))->content(), true);

        $this->assertSame(422, $result['status'] ?? null, json_encode($result));
        $this->assertArrayHasKey($bad, $result['data']['errors'] ?? []);
        $this->assertArrayNotHasKey($trimmed, $result['data']['errors'] ?? [], json_encode($result));
        $this->assertSame(self::SAVED, $this->saved());
    }

    public function test_a_port_with_a_sign_from_mcp_is_refused(): void
    {
        $this->withoutMiddleware();

        $result = json_decode((string) (new SystemEximConfigSetTool)->handle(new McpRequest(
            ['smarthost_provider' => 'smtp', 'smtp_host' => 'smtp.example.com', 'smtp_port' => '+587'],
        ))->content(), true);

        $this->assertSame(422, $result['status'] ?? null, json_encode($result));
        $this->assertArrayHasKey('smtp_port', $result['data']['errors'] ?? []);
        $this->assertSame(self::SAVED, $this->saved());
    }

    /**
     * Parallel saves share update-exim4.conf's one temp file in the mail container, so a save that waited out another
     * one is refused before anything is stored.
     */
    public function test_a_save_while_another_is_applied_answers_busy_and_stores_nothing(): void
    {
        Carbon::setTestNow(Carbon::now());
        Sleep::fake(syncWithCarbon: true);
        $this->assertTrue(Cache::lock(Exim::CONFIG_LOCK, 600)->get());

        try {
            $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'smtp', 'smtp_host' => 'relay.example.com', 'smtp_port' => '25'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', Exim::CONFIG_BUSY);
            $this->postJson('/api/system/exim-send-test-email', [
                'email' => 'ops@example.test',
                'config' => ['smtp_host' => 'relay.example.com'],
            ])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', Exim::CONFIG_BUSY);
        } finally {
            Cache::lock(Exim::CONFIG_LOCK)->forceRelease();
            Carbon::setTestNow();
        }

        $this->assertSame(self::SAVED, $this->saved());
    }

    private function saved(): mixed
    {
        return DB::table('settings')->where('name', 'exim')->value('value');
    }
}
