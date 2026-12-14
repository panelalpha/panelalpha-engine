<?php

namespace Tests\Feature;

use Tests\Attributes\SetsCache;
use Tests\Integration\Ssl\TestCertificates;
use Tests\TestCase;

/**
 * @depends Tests\Feature\ApiTokenTest::test_create_api_token
 * @depends Tests\Feature\UserTest::test_create_user
 * @depends Tests\Feature\UserDomainTest::test_create_domain
 */
class DomainsSslTest extends TestCase
{
    #[SetsCache('ssl_cert')]
    #[SetsCache('ssl_key')]
    public function test_install_ssl_cert(): void
    {
        $username = $this->getCacheAsString('user.username');
        $domainName = $this->getCacheAsString('domain.domain');
        $this->authenticate();

        $ssl = TestCertificates::selfSigned([$domainName]);
        $this->setCache('ssl_cert', $ssl['cert']);
        $this->setCache('ssl_key', $ssl['key']);

        $response = $this->putJson("/api/users/{$username}/domains/{$domainName}/install-ssl-cert", [
            'cert' => $ssl['cert'],
            'key'  => $ssl['key'],
        ]);
        $response->assertStatus(200);
    }

    public function test_installed_ssl_cert_details(): void
    {
        $username = $this->getCacheAsString('user.username');
        $domainName = $this->getCacheAsString('domain.domain');
        $this->authenticate();

        $response = $this->getJson("/api/users/{$username}/domains/{$domainName}/installed-ssl-cert");
        $response->assertStatus(200);
        $response->assertJsonPath('data.common_name', $domainName);
        $response->assertJsonStructure([
            'data' => ['common_name', 'issuer_name', 'issuer_common_name', 'not_before', 'not_after'],
        ]);
    }

    public function test_reinstall_ssl_cert(): void
    {
        $username = $this->getCacheAsString('user.username');
        $domainName = $this->getCacheAsString('domain.domain');
        $this->authenticate();

        $cert = $this->getCache('ssl_cert');
        $key = $this->getCache('ssl_key');
        assert(is_string($cert));
        assert(is_string($key));

        $response = $this->putJson("/api/users/{$username}/domains/{$domainName}/install-ssl-cert", [
            'cert' => $cert,
            'key'  => $key,
        ]);
        $response->assertStatus(200);
    }
}
