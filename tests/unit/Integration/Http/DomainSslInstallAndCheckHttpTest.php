<?php

namespace Tests\Integration\Http;

use App\Console\Commands\Ssl\ProjectCertInstall;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\LimitConcurrentRequests;
use App\Lib\Ssl\SslCheck;
use App\Lib\Ssl\TlsHandshake;
use App\Models\Domain;
use App\Models\User;
use App\System\Services\Webserver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Integration\Ssl\TestCertificates;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * Installing a certificate whose chain a client cannot build or whose PEM came indented, and checking what a domain
 * serves: a domain without SSL, and how many checks may run at once.
 */
class DomainSslInstallAndCheckHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $this->alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    /** The leaf's dates were checked and the bundle's were not: the API reported it installed and every client failed the chain. */
    public function test_a_ca_bundle_with_an_expired_intermediate_is_refused_naming_it(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root, 'Stale Intermediate');
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate, 90);
        $to = gmdate('Y-m-d H:i:s', (int) openssl_x509_parse($intermediate['cert'])['validTo_time_t']).' UTC';
        $this->travel(31)->days();

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => $intermediate['cert'].$root['cert']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ca.0', fn (string $message): bool => str_starts_with($message, "The CA bundle's certificate Stale Intermediate is valid from ")
                && str_ends_with($message, "so it expired on {$to}"));

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'].$intermediate['cert'], 'key' => $leaf['key']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', fn (string $message): bool => str_starts_with($message, "The CA bundle's certificate Stale Intermediate is valid from "));

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_ca_bundle_whose_certificates_are_in_date_is_still_accepted(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $leaf['key'], 'ca' => $intermediate['cert'].$root['cert']])
            ->assertOk();
    }

    public function test_the_console_refuses_what_the_api_refuses(): void
    {
        $leaf = TestCertificates::signedPairBy(['shop.test'], TestCertificates::authority());
        $other = TestCertificates::signedPairBy(['other.test'], TestCertificates::authority());

        $this->assertSame([1, 'No project domain called gone.test on this engine.'], $this->installFromConsole('gone.test', $leaf['cert'].$leaf['key']));
        $this->assertSame([1, 'The certificate is for other.test, which does not cover shop.test'], $this->installFromConsole('shop.test', $other['cert'].$other['key']));
        $this->assertSame([1, 'Invalid certificate/key'], $this->installFromConsole('shop.test', $leaf['cert'].$other['key']));
        $this->assertSame([1, 'The key field is required.'], $this->installFromConsole('shop.test', $leaf['cert']));
        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    /** @return array{int, string} the exit code and what it printed */
    private function installFromConsole(string $domain, string $pem): array
    {
        $command = new ProjectCertInstall;
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs([$pem]);

        return [$tester->execute(['domain' => $domain]), trim($tester->getDisplay())];
    }

    /** Pasted out of a document, every line indented: refused as "Invalid certificate/key" while the key matched. */
    public function test_an_indented_certificate_and_key_are_installed(): void
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);
        $leaf = TestCertificates::signedPairBy(['shop.test'], $intermediate);
        $indent = static fn (string $pem): string => "\n".preg_replace('/^/m', '    ', trim($pem))."\n  ";

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', [
            'cert' => $indent($leaf['cert']),
            'key' => $indent($leaf['key']),
            'ca' => $indent($intermediate['cert']),
        ])->assertOk();
    }

    /**
     * PHP reads a key encrypted with an empty passphrase, so it passed as matching; the webserver asks for the passphrase
     * and `nginx -t` refused the files once they were written.
     */
    public function test_an_encrypted_private_key_is_refused_before_anything_is_written(): void
    {
        $leaf = TestCertificates::signedPairBy(['shop.test'], TestCertificates::authority());
        $key = openssl_pkey_get_private($leaf['key']);
        $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);

        foreach (['' => 'an empty passphrase', 'secret' => 'a passphrase'] as $passphrase => $case) {
            openssl_pkey_export($key, $encrypted, (string) $passphrase);
            $this->assertStringContainsString('-----BEGIN ENCRYPTED PRIVATE KEY-----', $encrypted);

            $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', ['cert' => $leaf['cert'], 'key' => $encrypted])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['key'])
                ->assertJsonPath('errors.key.0', fn (string $message): bool => str_starts_with($message, 'The private key is encrypted'));
        }

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'), 'no certificate file was written');
    }

    /** The probe met the host's default certificate on 443 and reported it as the domain's: a domain_mismatch about to expire. */
    public function test_an_ssl_check_of_a_domain_without_ssl_says_so_and_shakes_no_hands(): void
    {
        $domain = $this->domain('plain.test', ['ssl_disabled' => true]);
        $handshake = new class extends TlsHandshake
        {
            public int $calls = 0;

            public function presented(string $address, string $serverName, int $port = 443): array
            {
                $this->calls++;

                return ['leaf' => null, 'intermediates' => [], 'error' => 'Connection refused'];
            }
        };

        $check = (new SslCheck($handshake))->forDomain($domain);

        $this->assertSame('ssl_disabled', $check['status']);
        $this->assertNull($check['public']);
        $this->assertNull($check['engine']);
        $this->assertNull($check['expires_at']);
        $this->assertSame(0, $handshake->calls);

        $this->getJson('/api/projects/alice/domains/plain.test/ssl-check')
            ->assertOk()
            ->assertJsonPath('data.status', 'ssl_disabled');
    }

    /** One token's burst of checks held every PHP-FPM worker and stalled every other API call 5 to 15 s. */
    public function test_only_a_few_ssl_checks_run_at_once(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/projects/alice/domains/shop.test/ssl-check', 'GET'));
        $limits = array_values(array_filter(
            $route->gatherMiddleware(),
            static fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, LimitConcurrentRequests::class.':ssl-check,'),
        ));

        $this->assertCount(1, $limits);
        [, $arguments] = explode(':', $limits[0], 2);
        [, $limit] = explode(',', $arguments);
        $this->assertGreaterThanOrEqual(1, (int) $limit);
        $this->assertLessThanOrEqual(6, (int) $limit);
    }

    /** @param array<string, mixed> $details */
    private function domain(string $name, array $details = []): Domain
    {
        /** @var Domain $domain */
        $domain = Domain::make([
            'user_id' => $this->alice->id,
            'domain' => $name,
            'type' => 'addon',
            'details' => ['document_root' => "/{$name}/public_html"] + $details,
        ]);
        $domain->save();

        return $domain;
    }
}
