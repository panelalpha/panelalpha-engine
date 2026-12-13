<?php

namespace Tests\Unit\Deploy\Dind;

use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Platform\Runtime\Images;
use PHPUnit\Framework\TestCase;
use Tests\Support\HostBuildTrustStoreFixtures;
use Tests\Support\LocalRoot;

/**
 * A host build container has no certificate authorities of its own: `node:{version}-bookworm-slim` ships an empty
 * `/etc/ssl/certs`. Node compiles its own root list in; other tools (Koel's Vite+ Rust core, Go, Rust and Python
 * clients using the system store) abort without one. Both halves are needed, measured against `node:20-bookworm-slim`
 * with `--use-openssl-ca` fetching npm's registry:
 *
 *     mount only            UNABLE_TO_GET_ISSUER_CERT_LOCALLY
 *     SSL_CERT_FILE only    UNABLE_TO_GET_ISSUER_CERT_LOCALLY
 *     both                  200
 *
 * The broker mounts the account image's bundle into every build at that path (test_account_builds.py); core names it.
 */
class HostBuildTrustStoreTest extends TestCase
{
    use HostBuildTrustStoreFixtures;

    private const CONTAINER_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    /**
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function build(array $env = []): array
    {
        return LocalRoot::build((new DindHostBuilder)->nodeBuildArgv(
            $this->account(),
            Images::NODE_IMAGE,
            'pnpm install --frozen-lockfile', 'pnpm build',
            $env
        ));
    }

    /**
     * OpenSSL's default CAfile in that image is `/usr/lib/ssl/cert.pem`, which
     * is absent. The variable is also what openssl-probe reads, which is how
     * rustls-native-certs -- and so Vite+ -- finds its roots.
     */
    public function test_ssl_cert_file_names_the_bundle_the_broker_mounts(): void
    {
        $this->assertSame(self::CONTAINER_BUNDLE, $this->build()['environment']['SSL_CERT_FILE'] ?? null);
    }

    /** A recipe that sets its own still wins: caller env is applied last. */
    public function test_a_recipe_may_override_it(): void
    {
        $this->assertSame('/app/certs/custom.pem', $this->build(['SSL_CERT_FILE' => '/app/certs/custom.pem'])['environment']['SSL_CERT_FILE'] ?? null);
    }
}
