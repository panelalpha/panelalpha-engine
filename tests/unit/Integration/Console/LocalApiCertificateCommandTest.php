<?php

namespace Tests\Integration\Console;

use App\Lib\Ssl\LocalApiCertificate;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** `system:local-api:certificate`: made once, kept across starts, a lost key replaced under the same CA. */
class LocalApiCertificateCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-local-api-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_a_first_start_makes_the_ca_and_the_certificate_for_the_internal_name(): void
    {
        $this->assertSame(0, $this->certify());

        $server = $this->file(LocalApiCertificate::SERVER_CERT);
        $this->assertSame(LocalApiCertificate::NAME, LocalApiCertificate::name($server));
        $this->assertTrue(LocalApiCertificate::issuedBy($server, $this->file(LocalApiCertificate::CA_CERT)));
        $this->assertSame('600', $this->mode(LocalApiCertificate::CA_KEY));
        $this->assertSame('600', $this->mode(LocalApiCertificate::SERVER_KEY));
        $this->assertSame('644', $this->mode(LocalApiCertificate::CA_CERT));
    }

    public function test_a_later_start_keeps_both(): void
    {
        $this->certify();
        $ca = $this->file(LocalApiCertificate::CA_CERT);
        $server = $this->file(LocalApiCertificate::SERVER_CERT);

        $this->assertSame(0, $this->certify());

        $this->assertSame($ca, $this->file(LocalApiCertificate::CA_CERT));
        $this->assertSame($server, $this->file(LocalApiCertificate::SERVER_CERT));
    }

    public function test_a_server_key_lost_gets_a_new_certificate_under_the_same_ca(): void
    {
        $this->certify();
        $ca = $this->file(LocalApiCertificate::CA_CERT);
        $server = $this->file(LocalApiCertificate::SERVER_CERT);
        unlink($this->dir.'/'.LocalApiCertificate::SERVER_KEY);

        $this->assertSame(0, $this->certify());

        $this->assertSame($ca, $this->file(LocalApiCertificate::CA_CERT));
        $this->assertNotSame($server, $this->file(LocalApiCertificate::SERVER_CERT));
        $this->assertTrue(LocalApiCertificate::pairs($this->file(LocalApiCertificate::SERVER_CERT), $this->file(LocalApiCertificate::SERVER_KEY)));
    }

    public function test_a_ca_whose_key_is_lost_is_made_again_with_its_certificate(): void
    {
        $this->certify();
        $ca = $this->file(LocalApiCertificate::CA_CERT);
        unlink($this->dir.'/'.LocalApiCertificate::CA_KEY);

        $this->assertSame(0, $this->certify());

        $this->assertNotSame($ca, $this->file(LocalApiCertificate::CA_CERT));
        $this->assertTrue(LocalApiCertificate::issuedBy(
            $this->file(LocalApiCertificate::SERVER_CERT),
            $this->file(LocalApiCertificate::CA_CERT)
        ));
    }

    private function certify(): int
    {
        return Artisan::call('system:local-api:certificate', ['--dir' => $this->dir]);
    }

    private function file(string $name): string
    {
        return (string) file_get_contents($this->dir.'/'.$name);
    }

    private function mode(string $name): string
    {
        return substr(sprintf('%o', fileperms($this->dir.'/'.$name)), -3);
    }
}
