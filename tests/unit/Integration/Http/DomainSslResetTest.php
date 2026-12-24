<?php

namespace Tests\Integration\Http;

use App\Console\Commands\Ssl\ProjectCertInstall;
use App\Exceptions\WebserverConfigRejectedException;
use App\Http\Middleware\Authenticate;
use App\Lib\Ssl\CertificateStatus;
use App\Models\Domain as DomainModel;
use App\Models\User;
use App\Lib\Ssl\CertificateFacts;
use App\System;
use App\System\Project;
use App\System\Services\Webserver;
use App\System\Services\Webserver\VhostLock;
use App\System\Services\Webserver\WebserverInterface;
use ArrayObject;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;
use Tests\Integration\Ssl\TestCertificates;

/**
 * `DELETE .../installed-ssl-cert`: the way back from a certificate somebody installed to the one this engine gives a
 * domain it has never certified, so nothing of the old one is served or renewed.
 */
class DomainSslResetTest extends TestCase
{
    use InMemoryDatabase;

    private const DOMAIN = 'shop.example.test';

    private const URL = '/api/projects/alice/domains/'.self::DOMAIN.'/installed-ssl-cert';

    private string $root;

    private ArrayObject $calls;

    private WebserverInterface $host;

    /** @var list<list<string>> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->root = sys_get_temp_dir().'/pa-ssl-reset-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/engine', 0777, true);
        putenv('PA_ROOT_LOCAL_ROOTS='.json_encode(['engine' => $this->root.'/engine']));
        $this->calls = new ArrayObject();
        $this->host = $this->createStub(WebserverInterface::class);
        $this->bindSystem();
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_a_custom_certificate_is_replaced_by_the_one_a_new_domain_gets(): void
    {
        $user = $this->project();
        $custom = $this->installCustomCertificate();
        $this->assertSame(
            'Custom Test CA',
            CertificateFacts::fromPem((string) file_get_contents($this->certFile('crt')))['issuer_name'] ?? null,
            'the domain starts on the certificate somebody installed'
        );
        $challenge = $this->acmeToken(self::DOMAIN);

        $this->expectHostReload();

        $this->deleteJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.common_name', self::DOMAIN)
            ->assertJsonPath('data.issuer_name', 'PanelAlpha')
            ->assertJsonPath('data.issuer', 'PanelAlpha')
            ->assertJsonPath('data.status', 'self_signed')
            ->assertJsonPath('data.self_signed', true)
            ->assertJsonPath('data.covers_domain', true);

        $cert = (string) file_get_contents($this->certFile('crt'));
        $this->assertNotSame(trim($custom['cert']), trim($cert), 'the installed certificate is gone');
        $this->assertNotSame(trim($custom['key']), trim((string) file_get_contents($this->certFile('key'))));
        $this->assertStringNotContainsString(trim($custom['cert']), (string) file_get_contents($this->certFile('ca')));
        $this->assertStringNotContainsString(trim($custom['cert']), (string) file_get_contents($this->certFile('pem')));

        $this->assertFileDoesNotExist($challenge, 'the ACME challenge state of the old certificate is forgotten');
        $this->assertContains('project-reload', $this->calls->getArrayCopy());
        $this->assertNotEmpty(
            array_filter($this->commands, static fn (array $argv): bool => ($argv[0] ?? '') === 'openssl'),
            'the engine signed a certificate of its own'
        );
        $this->assertSame('self_signed', $user->fresh()?->getDetails()['ssl']['status'] ?? null, 'details.ssl follows');
    }

    /** The API hides the panel's own project, so its certificate can come from the console only. */
    public function test_the_console_installs_a_certificate_read_from_standard_input(): void
    {
        $this->project();
        $intermediate = TestCertificates::intermediate(TestCertificates::authority());
        $leaf = TestCertificates::signedPairBy([self::DOMAIN], $intermediate);
        $this->expectHostReload();
        $command = new ProjectCertInstall;
        $command->setLaravel($this->app);
        $console = new CommandTester($command);
        $console->setInputs([$leaf['cert'].$intermediate['cert'].$leaf['key']]);

        $this->assertSame(0, $console->execute(['domain' => 'Shop.example.test']), $console->getDisplay());
        $this->assertSame('installed '.self::DOMAIN, trim($console->getDisplay()));
        $this->assertSame(trim($leaf['key']), trim((string) file_get_contents($this->certFile('key'))));
        $served = (string) file_get_contents($this->certFile('crt'));
        $this->assertStringStartsWith(trim($leaf['cert']), $served);
        $this->assertStringContainsString(trim($intermediate['cert']), $served);
        $this->assertContains('project-reload', $this->calls->getArrayCopy());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function domainTypes(): array
    {
        return [
            'main domain' => ['main'],
            'addon domain' => ['addon'],
            'subdomain' => ['sub'],
        ];
    }

    #[DataProvider('domainTypes')]
    public function test_a_main_an_addon_and_a_subdomain_all_take_the_way_back(string $type): void
    {
        $this->project($type);
        $custom = $this->installCustomCertificate();
        $this->expectHostReload();

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');

        $this->assertNotSame(trim($custom['cert']), trim((string) file_get_contents($this->certFile('crt'))));
    }

    public function test_a_second_call_answers_the_certificate_the_domain_carries(): void
    {
        $this->project();
        $this->installCustomCertificate();

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');
        $first = (string) file_get_contents($this->certFile('crt'));
        $this->commands = [];
        $this->expectHostReload(0);

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');

        $this->assertSame($first, (string) file_get_contents($this->certFile('crt')), 'the engine\'s own certificate stays');
        $this->assertSame([], $this->opensslCommands(), 'nothing is signed again');
    }

    public function test_a_certificate_issued_through_the_engine_is_not_issued_again(): void
    {
        $user = $this->project();
        $issued = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('Issuing Test CA'));
        app(System::class)->project($user)->domain($user->domains()->firstOrFail())
            ->putIssuedCertificate($issued['cert'], $issued['key']);
        $this->commands = [];
        $this->expectHostReload(0);

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.issuer_name', 'Issuing Test CA');

        $this->assertSame(trim($issued['cert']), trim((string) file_get_contents($this->certFile('crt'))));
        $this->assertSame([], $this->calls->getArrayCopy(), 'no reload, no issuance');
    }

    public function test_a_certificate_installed_over_an_issued_one_is_replaced(): void
    {
        $user = $this->project();
        $issued = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('Issuing Test CA'));
        $connection = app(System::class)->project($user)->domain($user->domains()->firstOrFail());
        $connection->putIssuedCertificate($issued['cert'], $issued['key']);
        $custom = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('Custom Test CA'));
        $connection->installCertificate($custom['cert'], $custom['key']);
        $this->expectHostReload();

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');

        $this->assertNotSame(trim($custom['cert']), trim((string) file_get_contents($this->certFile('crt'))));
    }

    public function test_a_domain_with_ssl_turned_off_is_refused(): void
    {
        $this->project(sslDisabled: true);
        $custom = $this->installCustomCertificate();
        $this->expectHostReload(0);

        $this->deleteJson(self::URL)
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'domain')
            ->assertJsonPath('problems.0.code', 'ssl_disabled');

        $this->assertSame(trim($custom['cert']), trim((string) file_get_contents($this->certFile('crt'))));
        $this->assertSame([], $this->calls->getArrayCopy());
    }

    public function test_an_unknown_domain_or_project_is_not_found(): void
    {
        $this->project();

        $this->deleteJson('/api/projects/alice/domains/missing.example.test/installed-ssl-cert')->assertNotFound();
        $this->deleteJson('/api/projects/nobody/domains/'.self::DOMAIN.'/installed-ssl-cert')->assertNotFound();
    }

    public function test_the_command_takes_the_same_way_back(): void
    {
        $this->project();
        $custom = $this->installCustomCertificate();

        $this->assertSame(0, Artisan::call('ssl:project-cert:remove', ['domain' => self::DOMAIN]));
        $this->assertStringContainsString(self::DOMAIN.' is on a certificate the engine made', Artisan::output());
        $this->assertNotSame(trim($custom['cert']), trim((string) file_get_contents($this->certFile('crt'))));
    }

    public function test_the_command_refuses_a_domain_with_ssl_turned_off(): void
    {
        $this->project(sslDisabled: true);

        $this->assertSame(1, Artisan::call('ssl:project-cert:remove', ['domain' => self::DOMAIN]));
        $this->assertStringContainsString('SSL turned off', Artisan::output());
    }

    /**
     * An install and a removal of the same name sent together wrote over each other's files, and one of
     * them answered a bare 500 (the panel's 502). The removal waits for the vhost lock an install or a domain change
     * holds, as the install does.
     */
    public function test_a_certificate_removal_waits_for_a_change_holding_the_vhost_lock(): void
    {
        config(['webserver.vhost_lock_wait_seconds' => 1]);
        $this->project();
        $this->installCustomCertificate();
        Log::spy();
        $install = Cache::lock(VhostLock::KEY, 10);
        $this->assertTrue($install->get());

        try {
            $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');
        } finally {
            $install->release();
        }

        Log::shouldHaveReceived('warning')
            ->withArgs(static fn (string $message): bool => str_contains($message, 'without their lock'))
            ->once();
    }

    /**
     * A chain sent leaf, root, intermediate was installed and served in that order, so a client that takes
     * the chain as given could not verify the site the engine reported as installed.
     */
    public function test_a_chain_sent_with_the_root_before_its_intermediate_is_installed_in_signing_order(): void
    {
        $this->project();
        [$leaf, $intermediate, $root] = $this->chain();

        $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', [
            'cert' => $leaf['cert'].$root['cert'].$intermediate['cert'],
            'key' => $leaf['key'],
        ])->assertOk();

        $expected = [self::block($leaf['cert']), self::block($intermediate['cert']), self::block($root['cert'])];
        $this->assertSame($expected, $this->blocksIn('pem'), 'served leaf, intermediate, root');
        $this->assertSame($expected, $this->blocksIn('crt'), 'the certificate field keeps all three, in order');
    }

    /**
     * A certificate somebody installed is theirs whatever its issuer says: one self-signed as "PanelAlpha" read as the
     * engine's own, so a removal answered 200 and left it in place.
     */
    public function test_an_installed_certificate_that_names_panelalpha_as_its_issuer_is_still_removed(): void
    {
        $this->project();
        $own = TestCertificates::selfSignedAs([self::DOMAIN], 'PanelAlpha');
        $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', $own)->assertOk();
        $this->assertSame('PanelAlpha', CertificateFacts::fromPem((string) file_get_contents($this->certFile('crt')))['issuer_name'] ?? null);
        $this->expectHostReload();

        $this->deleteJson(self::URL)->assertOk();

        $this->assertNotSame(trim($own['cert']), trim((string) file_get_contents($this->certFile('crt'))), 'the installed certificate is gone');
        $this->assertNotSame(trim($own['key']), trim((string) file_get_contents($this->certFile('key'))));
    }

    public function test_a_ca_bundle_sent_root_first_is_installed_in_signing_order(): void
    {
        $this->project();
        [$leaf, $intermediate, $root] = $this->chain();

        $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', [
            'cert' => $leaf['cert'],
            'key' => $leaf['key'],
            'ca' => $root['cert'].$intermediate['cert'],
        ])->assertOk();

        $this->assertSame(
            [self::block($leaf['cert']), self::block($intermediate['cert']), self::block($root['cert'])],
            $this->blocksIn('pem'),
        );
        $this->assertSame([self::block($leaf['cert'])], $this->blocksIn('crt'), 'the certificate file holds the leaf alone');
        $this->assertSame([self::block($intermediate['cert']), self::block($root['cert'])], $this->blocksIn('ca'));
    }

    public function test_a_ca_bundle_in_signing_order_is_installed_as_sent(): void
    {
        $this->project();
        [$leaf, $intermediate, $root] = $this->chain();
        $bundle = "# Issuing CA\n".$intermediate['cert']."subject=Throwaway Test Root\n".$root['cert'];

        $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', [
            'cert' => $leaf['cert'],
            'key' => $leaf['key'],
            'ca' => $bundle,
        ])->assertOk();

        $this->assertSame(trim($bundle).PHP_EOL, (string) file_get_contents($this->certFile('ca')), 'comment lines and all');
    }

    /**
     * The host refused the new certificate after the project's webserver had loaded it: the files went back, and that
     * webserver kept serving the refused one until something reloaded it.
     */
    public function test_a_certificate_the_host_refuses_is_put_back_and_the_project_webserver_reloaded(): void
    {
        $this->project();
        $custom = $this->installCustomCertificate();
        $this->host = $this->createStub(WebserverInterface::class);
        $this->host->method('reload')->willThrowException(new WebserverConfigRejectedException);
        $this->bindSystem();
        $refused = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('Refused Test CA'));

        $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', $refused)
            ->assertStatus(409)
            ->assertJsonPath('code', WebserverConfigRejectedException::CODE);

        $this->assertSame(trim($custom['cert']), trim((string) file_get_contents($this->certFile('crt'))), 'the certificate it had is back');
        $this->assertSame(
            ['project-reload', 'project-reload'],
            $this->calls->getArrayCopy(),
            'the project webserver loads the new files, then the old ones again'
        );
    }

    /** `details.ssl`, which a container project reports its certificate from, kept the one an install replaced. */
    public function test_an_installed_certificate_is_the_one_the_project_reports(): void
    {
        $user = $this->project();
        $first = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('First Test CA'), 30);
        $second = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('Second Test CA'), 60);

        foreach (['first' => $first, 'second' => $second] as $which => $pair) {
            $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', $pair)->assertOk();

            $expected = CertificateStatus::of(CertificateFacts::fromPem($pair['cert']) ?? [], self::DOMAIN)['expires_at'];
            $this->assertNotNull($expected);
            $this->assertSame($expected, $user->fresh()?->getDetails()['ssl']['expires_at'] ?? null, "details.ssl follows the {$which} install");
        }
    }

    /** A bundle that only repeats the certificate put the certificate twice into the chain nginx serves. */
    public function test_a_ca_bundle_that_repeats_the_certificate_is_served_once(): void
    {
        $this->project();
        $pair = TestCertificates::selfSigned([self::DOMAIN]);

        $this->putJson('/api/projects/alice/domains/'.self::DOMAIN.'/install-ssl-cert', [
            'cert' => $pair['cert'],
            'key' => $pair['key'],
            'ca' => "\n".$pair['cert'],
        ])->assertOk();

        $this->assertSame([self::block($pair['cert'])], $this->blocksIn('pem'), 'served once');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.cabundle', '');
    }

    /**
     * The host vhost serves the challenge directory only while a token is in it: a reset that forgot the tokens and
     * did not render the vhost again left that alias in place.
     */
    public function test_a_reset_that_forgets_challenges_renders_the_host_vhost_again(): void
    {
        $this->project();
        $this->installCustomCertificate();
        $challenge = $this->acmeToken(self::DOMAIN);
        $this->expectHostRender(1);

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');

        $this->assertFileDoesNotExist($challenge);
    }

    /** The certificate is already reset when the vhost is rendered again, so a render that fails does not fail the removal. */
    public function test_a_failed_render_after_forgetting_challenges_still_answers_the_reset(): void
    {
        $this->project();
        $this->installCustomCertificate();
        $challenge = $this->acmeToken(self::DOMAIN);
        $this->host = $this->createMock(WebserverInterface::class);
        $this->host->expects($this->once())->method('reload');
        $this->host->expects($this->once())->method('rebuildDomainConfig')->willThrowException(new \RuntimeException('render failed'));
        $this->bindSystem();
        Log::spy();

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');

        $this->assertFileDoesNotExist($challenge);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'render failed'));
    }

    public function test_a_reset_with_no_challenges_renders_no_vhost_again(): void
    {
        $this->project();
        $this->installCustomCertificate();
        $this->expectHostRender(0);

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.status', 'self_signed');
    }

    /** @return array{array{cert: string, key: string}, array{cert: string, key: \OpenSSLAsymmetricKey}, array{cert: string, key: \OpenSSLAsymmetricKey}} */
    private function chain(): array
    {
        $root = TestCertificates::authority();
        $intermediate = TestCertificates::intermediate($root);

        return [TestCertificates::signedPairBy([self::DOMAIN], $intermediate), $intermediate, $root];
    }

    /** @return list<string> the certificates in one of the domain's files, in the order they are written */
    private function blocksIn(string $extension): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', (string) file_get_contents($this->certFile($extension)), $m);

        return $m[0];
    }

    private static function block(string $pem): string
    {
        preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $m);

        return $m[0];
    }

    /** @return list<list<string>> */
    private function opensslCommands(): array
    {
        return array_values(array_filter($this->commands, static fn (array $argv): bool => ($argv[0] ?? '') === 'openssl'));
    }

    /** The host webserver is only reloaded for a certificate that changed. */
    private function expectHostReload(int $times = 1): void
    {
        $this->host = $this->createMock(WebserverInterface::class);
        $this->host->expects($this->exactly($times))->method('reload');
        $this->bindSystem();
    }

    /** One reload, and $renders renders of this domain's host vhost. */
    private function expectHostRender(int $renders): void
    {
        $this->host = $this->createMock(WebserverInterface::class);
        $this->host->expects($this->once())->method('reload');
        $this->host->expects($this->exactly($renders))->method('rebuildDomainConfig')
            ->with($this->callback(static fn (DomainModel $domain): bool => $domain->domain === self::DOMAIN));
        $this->bindSystem();
    }

    private function project(string $type = 'main', bool $sslDisabled = false): User
    {
        $user = $this->makeUser('alice', ['template' => 'dind'], self::DOMAIN);

        $details = ['document_root' => '/'.self::DOMAIN.'/public_html'];
        if ($sslDisabled) {
            $details['ssl_disabled'] = true;
        }
        if ($type === 'sub') {
            $details['parent_domain'] = 'example.test';
        }

        $domain = DomainModel::make([
            'user_id' => $user->id,
            'domain' => self::DOMAIN,
            'type' => $type,
            'details' => $details,
        ]);
        $domain->save();

        return $user;
    }

    /**
     * The four files `PUT .../install-ssl-cert` leaves behind, from an authority of the test's own.
     *
     * @return array{cert: string, key: string}
     */
    private function installCustomCertificate(): array
    {
        $pair = TestCertificates::signedPairBy([self::DOMAIN], TestCertificates::authority('Custom Test CA'));

        if (! is_dir(dirname($this->certFile('crt')))) {
            mkdir(dirname($this->certFile('crt')), 0777, true);
        }
        file_put_contents($this->certFile('crt'), trim($pair['cert']).PHP_EOL);
        file_put_contents($this->certFile('key'), trim($pair['key']).PHP_EOL);
        file_put_contents($this->certFile('ca'), trim($pair['cert']).PHP_EOL);
        file_put_contents($this->certFile('pem'), trim($pair['cert']).PHP_EOL);

        return $pair;
    }

    /** A challenge token a failed ACME issuance would leave, in the directory the vhost serves. */
    private function acmeToken(string $domain): string
    {
        $dir = $this->root.'/engine/data/webserver/acme-challenges/'.$domain;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/leftover-token', 'token.thumbprint');

        return $dir;
    }

    private function certFile(string $extension): string
    {
        return $this->root.'/users/alice/ssl-certs/'.self::DOMAIN.'.'.$extension;
    }

    private function bindSystem(): void
    {
        $test = $this;
        $calls = $this->calls;
        $host = $this->host;

        $system = new class($test, $calls, $host) extends System
        {
            public function __construct(
                private readonly DomainSslResetTest $test,
                private readonly ArrayObject $calls,
                private readonly WebserverInterface $host,
            ) {}

            public function engineDirPath(): string
            {
                return $this->test->rootForTest().'/engine';
            }

            public function homesDirPath(): string
            {
                return $this->test->rootForTest().'/home';
            }

            public function projectDirPath(string $username): string
            {
                return $this->test->rootForTest().'/users/'.$username;
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->test->rootForTest().'/home/'.$username;
            }

            public function fileExists(string $path): bool
            {
                return is_file($path);
            }

            public function directoryExists(string $path): bool
            {
                return is_dir($path);
            }

            public function fileGetContents(string $path): string
            {
                return (string) file_get_contents($path);
            }

            public function webserver(): Webserver
            {
                $host = $this->host;

                return new class($this, $host) extends Webserver
                {
                    public function __construct(System $system, private readonly WebserverInterface $host)
                    {
                        parent::__construct($system);
                    }

                    public function driver(?string $slug = null): WebserverInterface
                    {
                        return $this->host;
                    }

                    /** No shared PHP webserver behind the front. */
                    public function phpServerDriver(): ?WebserverInterface
                    {
                        return null;
                    }
                };
            }

            public function project(User $model): Project
            {
                $calls = $this->calls;

                return new class($this, $model, $calls) extends Project
                {
                    public function __construct(System $system, User $user, private readonly ArrayObject $calls)
                    {
                        parent::__construct($system, $user);
                    }

                    public function reloadWebserver(): void
                    {
                        $this->calls->append('project-reload');
                    }
                };
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if (is_array($cmd) && ($cmd[0] ?? '') === 'test' && isset($cmd[2])) {
                    $exists = match ($cmd[1] ?? '') {
                        '-e' => file_exists($cmd[2]),
                        '-f' => is_file($cmd[2]),
                        '-d' => is_dir($cmd[2]),
                        default => false,
                    };

                    return $exists ? FakeProcess::ok() : FakeProcess::failed();
                }
                if (is_array($cmd) && LocalRoot::action($cmd) === 'files.listAllNames') {
                    $dir = (string) (LocalRoot::values($cmd)[0] ?? '');

                    return is_dir($dir) ? FakeProcess::ok(implode("\n", (array) scandir($dir))."\n") : FakeProcess::failed();
                }

                return FakeProcess::forCommand($cmd);
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return $this->test->runPlanned($cmd);
            }
        };

        $this->app->instance(System::class, $system);
    }

    public function rootForTest(): string
    {
        return $this->root;
    }

    /**
     * Runs the command the root broker would have run for the request, as the test user: the certificate files land
     * where the vhost loads them, without root and without a host.
     */
    public function runPlanned(string|array $cmd): string
    {
        $argv = is_array($cmd) ? LocalRoot::plain($cmd) : [];
        $this->commands[] = $argv === [] ? (is_array($cmd) ? $cmd : [$cmd]) : $argv;
        if ($argv === []) {
            return '';
        }

        $process = new Process($argv);
        $process->run();

        if (! $process->isSuccessful() && ! in_array(basename($argv[0]), ['chown', 'chgrp'], true)) {
            throw new \RuntimeException('planned command failed: '.$process->getErrorOutput());
        }

        return $process->getOutput();
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
