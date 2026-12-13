<?php

namespace Tests\Integration\Deploy\Dind;

use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\System\Privileged\RootAccountDocker;
use PHPUnit\Framework\TestCase;
use Tests\Support\HostBuildTrustStoreFixtures;
use Tests\Support\LocalRoot;

/**
 * A host build container has no certificate authorities of its own.
 *
 * `node:{version}-bookworm-slim`, what the catalogue resolves for every Node
 * build, ships an empty `/etc/ssl/certs`. Node compiles its own root list in;
 * Go, Rust and Python tools that verify TLS through the system store (Vite+'s
 * Rust core, for one) abort without roots.
 *
 * The mount and SSL_CERT_FILE are needed together. Against
 * `node:20-bookworm-slim` with `--use-openssl-ca`, fetching npm's registry:
 *
 *     mount only            UNABLE_TO_GET_ISSUER_CERT_LOCALLY
 *     SSL_CERT_FILE only    UNABLE_TO_GET_ISSUER_CERT_LOCALLY
 *     both                  200
 */
class HostBuildTrustStoreTest extends TestCase
{
    use HostBuildTrustStoreFixtures;

    /** The sandboxing this sits inside is not loosened to make room for it. */
    public function test_the_sandbox_is_intact(): void
    {
        $request = (new DindHostBuilder)->nodeBuildArgv(
            $this->account(),
            Images::NODE_IMAGE,
            'pnpm install --frozen-lockfile', 'pnpm build'
        );
        $build = LocalRoot::build($request);

        $this->assertTrue(RootAccountDocker::isBuildRequest($request));
        $this->assertSame('koel', $build['account']);
        $this->assertSame('2g', $build['memory']);
    }
}
