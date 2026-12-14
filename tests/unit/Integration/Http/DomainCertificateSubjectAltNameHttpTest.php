<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System\Services\Webserver;
use Tests\Integration\Ssl\TestCertificates;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/** Browsers take a certificate's names from its subjectAltName alone, so one without a host there covers no domain. */
class DomainCertificateSubjectAltNameHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($alice, 'shop.test');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_a_certificate_naming_the_domain_only_as_its_common_name_is_refused(): void
    {
        $pair = self::selfSignedWith('shop.test', null);

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', $pair)
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', 'The certificate names shop.test only as its common name and has no subjectAltName, which browsers require, so it does not cover shop.test');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_certificate_whose_subject_alt_name_holds_no_host_is_refused(): void
    {
        $pair = self::selfSignedWith('shop.test', 'email:admin@shop.test');

        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', $pair)
            ->assertUnprocessable()
            ->assertJsonPath('errors.cert.0', 'The certificate names shop.test only as its common name and has no subjectAltName, which browsers require, so it does not cover shop.test');

        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }

    public function test_a_certificate_naming_the_domain_in_its_subject_alt_name_is_installed(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test/install-ssl-cert', TestCertificates::selfSigned(['shop.test']))
            ->assertOk();
    }

    /** @return array{cert: string, key: string} */
    private static function selfSignedWith(string $commonName, ?string $subjectAltName): array
    {
        $config = (string) tempnam(sys_get_temp_dir(), 'pa-ssl-test-');
        file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[leaf]\nbasicConstraints = CA:FALSE\n"
            .($subjectAltName === null ? '' : "subjectAltName = {$subjectAltName}\n"));
        try {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            assert($key instanceof \OpenSSLAsymmetricKey);
            $options = ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'leaf'];
            $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);
            $cert = openssl_csr_sign($csr, null, $key, 30, $options, random_int(1, PHP_INT_MAX));
            openssl_x509_export($cert, $certPem);
            openssl_pkey_export($key, $keyPem);
        } finally {
            @unlink($config);
        }

        return ['cert' => $certPem, 'key' => $keyPem];
    }
}
