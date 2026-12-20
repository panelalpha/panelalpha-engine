<?php

namespace Tests\Unit\Ssl;

use App\Lib\Ssl\LocalApiCertificate;
use PHPUnit\Framework\TestCase;

/** The engine-internal CA and the local API's certificate: issued, recognised, and renewed only when they must be. */
class LocalApiCertificateTest extends TestCase
{
    public function test_a_server_certificate_names_the_internal_name_alone_and_chains_to_its_ca(): void
    {
        [$ca, $caKey] = LocalApiCertificate::issueAuthority();
        [$server, $serverKey] = LocalApiCertificate::issueServer($ca, $caKey);

        $this->assertTrue(LocalApiCertificate::pairs($ca, $caKey));
        $this->assertTrue(LocalApiCertificate::pairs($server, $serverKey));
        $this->assertSame(LocalApiCertificate::NAME, LocalApiCertificate::name($server));
        $this->assertSame('DNS:'.LocalApiCertificate::NAME, openssl_x509_parse($server)['extensions']['subjectAltName']);
        $this->assertTrue(LocalApiCertificate::issuedBy($server, $ca));
        $this->assertTrue(LocalApiCertificate::serves($server, $ca));
        $this->assertSame(['CN' => 'PanelAlpha Engine local API'], openssl_x509_parse($server)['subject']);
        $this->assertSame(['CN' => 'PanelAlpha Engine internal CA'], openssl_x509_parse($server)['issuer']);
    }

    public function test_the_name_is_one_no_public_dns_answers_for(): void
    {
        $this->assertStringEndsWith('.internal', LocalApiCertificate::NAME);
        $this->assertSame(2011, LocalApiCertificate::PORT);
    }

    public function test_the_ca_may_sign_and_the_server_certificate_may_not(): void
    {
        [$ca, $caKey] = LocalApiCertificate::issueAuthority();
        [$server] = LocalApiCertificate::issueServer($ca, $caKey);

        $this->assertStringContainsString('CA:TRUE', (string) openssl_x509_parse($ca)['extensions']['basicConstraints']);
        $this->assertStringContainsString('CA:FALSE', (string) openssl_x509_parse($server)['extensions']['basicConstraints']);
        $this->assertStringContainsString('TLS Web Server Authentication', (string) openssl_x509_parse($server)['extensions']['extendedKeyUsage']);
    }

    public function test_a_client_pinned_to_the_ca_verifies_the_server_certificate(): void
    {
        [$ca, $caKey] = LocalApiCertificate::issueAuthority();
        [$server] = LocalApiCertificate::issueServer($ca, $caKey);
        $bundle = (string) tempnam(sys_get_temp_dir(), 'ca');
        file_put_contents($bundle, $ca);

        try {
            $this->assertTrue(openssl_x509_checkpurpose($server, X509_PURPOSE_SSL_SERVER, [$bundle]));
        } finally {
            unlink($bundle);
        }
    }

    public function test_a_certificate_from_another_ca_is_not_the_one_served(): void
    {
        [$ca] = LocalApiCertificate::issueAuthority();
        [$otherCa, $otherKey] = LocalApiCertificate::issueAuthority();
        [$foreign] = LocalApiCertificate::issueServer($otherCa, $otherKey);

        $this->assertFalse(LocalApiCertificate::serves($foreign, $ca));
        $this->assertFalse(LocalApiCertificate::pairs($ca, $otherKey));
    }

    public function test_a_certificate_within_a_year_of_its_end_is_renewed(): void
    {
        [$ca, $caKey] = LocalApiCertificate::issueAuthority();
        [$server] = LocalApiCertificate::issueServer($ca, $caKey);
        $end = (int) openssl_x509_parse($server)['validTo_time_t'];

        $this->assertTrue(LocalApiCertificate::serves($server, $ca, $end - 400 * 86400));
        $this->assertFalse(LocalApiCertificate::serves($server, $ca, $end - 300 * 86400));
    }

    public function test_only_an_entry_for_the_internal_name_is_one(): void
    {
        $this->assertTrue(LocalApiCertificate::isHostEntry(LocalApiCertificate::NAME.':host'));
        $this->assertFalse(LocalApiCertificate::isHostEntry('sites-db:host'));
        $this->assertFalse(LocalApiCertificate::isHostEntry('x'.LocalApiCertificate::NAME.':host'));
        $this->assertFalse(LocalApiCertificate::isHostEntry(null));
    }

    public function test_text_that_is_no_certificate_is_none(): void
    {
        $this->assertNull(LocalApiCertificate::name('not a certificate'));
        $this->assertFalse(LocalApiCertificate::issuedBy('x', 'y'));
        $this->assertFalse(LocalApiCertificate::serves('x', 'y'));
    }
}
