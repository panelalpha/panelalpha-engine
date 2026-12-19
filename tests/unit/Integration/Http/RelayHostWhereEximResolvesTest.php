<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Http\OutboundUrl;
use App\Models\Setting;
use App\Rules\RelayHost;
use App\System;
use App\System\Services\Exim;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Exim runs in the mail container, on the host's network with the host's /etc/hosts and glibc's reading of numeric
 * names, while the relay check resolved names in core: `0x7f000001` and the host's own name (a loopback address in
 * the host's /etc/hosts) resolved to nothing here, passed, and Exim connected to the host's loopback.
 */
class RelayHostWhereEximResolvesTest extends TestCase
{
    use InMemoryDatabase;

    private const SAVED = '{"smarthost_provider":"smtp","smtp_host":"smtp.example.com","smtp_port":"587"}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::set('exim', self::SAVED);
        OutboundUrl::setResolverForTests(static fn (string $host): array => []);
        RelayHost::resolveInMailServerWith(static fn (string $host): array => $host === 'pa-host' ? [TestNetwork::HOSTNAME_LOOPBACK] : []);
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        RelayHost::resolveInMailServerWith(null);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function loopbackNames(): array
    {
        return [
            'hexadecimal' => ['0x7f000001'],
            'octal, short' => ['0177.1'],
            'hexadecimal parts' => ['0x7f.0x0.0x0.0x1'],
            'the host\'s own name' => ['pa-host'],
        ];
    }

    #[DataProvider('loopbackNames')]
    public function test_a_name_exim_reaches_loopback_by_is_refused(string $host): void
    {
        $this->putJson('/api/system/exim-config', ['smarthost_provider' => 'smtp', 'smtp_host' => $host, 'smtp_port' => '25'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['smtp_host']);
        $this->postJson('/api/system/exim-send-test-email', [
            'email' => 'ops@example.test',
            'config' => ['smarthost_provider' => 'smtp', 'smtp_host' => $host, 'smtp_port' => '1'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.smtp_host']);
        $this->postJson('/api/system/exim-send-test-email', [
            'email' => 'ops@example.test',
            'config' => ['smarthost_provider' => 'amazon_ses', 'amazon_ses_smtp_endpoint' => $host, 'amazon_ses_starttls_port' => '587',
                'amazon_ses_smtp_username' => 'AKIA', 'amazon_ses_smtp_password' => 'secret'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.amazon_ses_smtp_endpoint']);

        $this->assertSame(self::SAVED, Setting::get('exim'));
    }

    public function test_a_relay_on_a_private_or_public_address_still_passes(): void
    {
        RelayHost::resolveInMailServerWith(static fn (string $host): array => [TestNetwork::PRIVATE_10]);

        foreach (['relay.internal', TestNetwork::public(25), '0x0a000001'] as $host) {
            $validator = Validator::make(['smtp_host' => $host], ['smtp_host' => [new RelayHost]]);
            $this->assertFalse($validator->fails(), $host.': '.json_encode($validator->errors()->all()));
        }
    }

    /** What getent prints in the mail container: an address and a socket type a line, each address three times. */
    public function test_the_mail_server_addresses_are_read_from_getent(): void
    {
        $own = str_pad(TestNetwork::HOSTNAME_LOOPBACK, 16);
        $output = "{$own}STREAM pa-host\n{$own}DGRAM  \n{$own}RAW    \n"
            ."2001:db8::5     STREAM \n";
        $system = new class ($output) extends System {
            /** @var list<string> */
            public array $cmd = [];

            public function __construct(private string $output)
            {
            }

            public function composeFilePath(): string
            {
                return '/opt/panelalpha/shared-hosting/docker-compose.yml';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->cmd = (array) $cmd;
                $process = new Process(['printf', '%s', $this->output]);
                $process->run();

                return $process;
            }
        };

        $this->assertSame([TestNetwork::HOSTNAME_LOOPBACK, '2001:db8::5'], (new Exim($system))->mailServerAddresses('pa-host'));
        $this->assertContains('compose.eximResolveHost', $system->cmd);
        $this->assertSame('pa-host', end($system->cmd));
    }
}
