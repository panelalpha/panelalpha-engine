<?php

namespace Tests\Integration\Deploy\Source;

use App\Lib\Deploy\Source\RepositoryAddress;
use App\Lib\Http\OutboundUrl;
use App\Lib\Net\EgressRefusedException;
use App\Models\Setting;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Core opens git connections from its own container, whose network reaches
 * the metadata service and the registries. The guard refuses a
 * repository on a private, loopback, link-local or reserved address -- IPv6
 * included, which the old IPv4-only check missed.
 */
class RepositoryAddressTest extends TestCase
{
    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        OutboundUrl::setPolicyForTests(null, null);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'ipv4 loopback' => ['https://' . TestNetwork::LOOPBACK . ':5000/o/r.git'],
            'ipv4 private 10/8' => ['https://' . TestNetwork::private(5) . '/o/r.git'],
            'cloud metadata' => ['https://' . TestNetwork::METADATA . '/o/r.git'],
            'ipv6 loopback literal' => ['https://[::1]/o/r.git'],
            'ipv6 unique-local literal' => ['https://[fd00::1]/o/r.git'],
            'ipv6 mapped metadata' => ['https://[::ffff:' . TestNetwork::METADATA . ']/o/r.git'],
            'scp-style private' => ['git@' . TestNetwork::private(5) . ':o/r.git'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_repository_on_a_private_address_is_refused(string $repo): void
    {
        $this->assertTrue(RepositoryAddress::refused($repo), $repo);
        $this->assertSame('host_refused', RepositoryAddress::problem($repo)['code'] ?? null);
    }

    /** A host with only an AAAA record is refused, which IPv4-only missed. */
    public function test_a_host_whose_only_record_is_internal_is_refused(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => ['fd00::1']);

        $this->assertTrue(RepositoryAddress::refused('https://code.internal/o/r.git'));
    }

    /** One internal record among public ones is refused too (a rebind attempt). */
    public function test_a_host_with_a_mixed_answer_is_refused(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::public(7), TestNetwork::private(5)]);

        $this->assertTrue(RepositoryAddress::refused('https://rebind.example/o/r.git'));
    }

    /**
     * The host's own public address is in no refused range, yet a remote on it reached the engine's API and the web
     * server's admin port on the host itself.
     */
    public function test_a_repository_on_the_engines_own_address_is_refused(): void
    {
        $own = TestNetwork::routable(9);
        Setting::setRuntimeSettings(['default_ipv4' => $own, 'default_ipv6' => '']);
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'self.example' ? [$own] : [TestNetwork::routable(4)]);

        foreach (["http://{$own}:2011/api/system/info", 'https://self.example/o/r.git', "git@{$own}:o/r.git"] as $repo) {
            $this->assertTrue(RepositoryAddress::refused($repo), $repo);
            $this->assertStringContainsString("this engine's own address", (string) (RepositoryAddress::problem($repo)['message'] ?? ''));
        }
        $this->assertFalse(RepositoryAddress::refused('https://github.com/owner/repo.git'));

        OutboundUrl::setPolicyForTests(null, ['self.example']);
        $this->assertFalse(RepositoryAddress::refused('https://self.example/o/r.git'), 'EGRESS_ALLOW_HOSTS names it');
    }

    public function test_a_public_repository_is_allowed(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::routable(4)]);

        $this->assertFalse(RepositoryAddress::refused('https://github.com/owner/repo.git'));
        $this->assertFalse(RepositoryAddress::refused('git@github.com:owner/repo.git'));
    }

    /**
     * git and libcurl parse numeric IPv4 forms PHP's resolver does not, so a
     * host that does not resolve is not one the engine can check.
     *
     * @return array<string, array{string}>
     */
    public static function hostsPhpDoesNotResolve(): array
    {
        return [
            'hexadecimal loopback' => ['http://0x7f000001/x.git'],
            'decimal integer loopback' => ['http://2130706433/x.git'],
            'octal loopback' => ['http://0177.0.0.1/x.git'],
            'hexadecimal metadata' => ['http://0xa9fea9fe/x.git'],
            'a name nothing answers for' => ['https://unreachable.invalid/o/r.git'],
        ];
    }

    #[DataProvider('hostsPhpDoesNotResolve')]
    public function test_a_host_the_engine_cannot_resolve_is_refused(string $repo): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => []);

        $this->assertTrue(RepositoryAddress::refused($repo), $repo);
        $this->assertSame('host_refused', RepositoryAddress::problem($repo)['code'] ?? null);
    }

    /**
     * Whatever the system resolver makes of a numeric IPv4 form, it is refused:
     * glibc reads it as the loopback or metadata address, another resolver not at all.
     *
     * @return array<string, array{string}>
     */
    public static function numericForms(): array
    {
        return [
            'hexadecimal loopback' => ['0x7f000001'],
            'decimal integer loopback' => ['2130706433'],
            'octal loopback' => ['0177.0.0.1'],
            'hexadecimal metadata' => ['0xa9fea9fe'],
            'short loopback' => ['127.1'],
        ];
    }

    #[DataProvider('numericForms')]
    public function test_a_numeric_ipv4_form_has_no_address_core_may_connect_to(string $host): void
    {
        $this->expectException(EgressRefusedException::class);

        RepositoryAddress::checkedAddress($host);
    }

    public function test_the_checked_address_is_the_one_resolved_and_a_literal_is_itself(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::routable(4), '2606:50c0:8000::153']);

        $this->assertSame(TestNetwork::routable(4), RepositoryAddress::checkedAddress('github.com'));
        $this->assertSame(TestNetwork::routable(4), RepositoryAddress::checkedAddress(TestNetwork::routable(4)));
    }

    public function test_a_refused_host_names_the_address_it_resolved_to(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::METADATA]);

        try {
            RepositoryAddress::checkedAddress('metadata.example.test');
            $this->fail('An internal address was allowed.');
        } catch (EgressRefusedException $e) {
            $this->assertSame(
                'metadata.example.test resolves to ' . TestNetwork::METADATA . ', which this engine does not fetch from.'
                    . ' No setting allows it: loopback, link-local, multicast, reserved and documentation addresses are never fetched from.',
                $e->getMessage(),
            );
        }
    }

    /** A git source on a private address kept "does not fetch from" but lost the setting that allows it. */
    public function test_a_refused_repository_keeps_the_guards_advice(): void
    {
        OutboundUrl::setPolicyForTests(false, []);

        $private = RepositoryAddress::problem('http://' . TestNetwork::private(25) . ':2011/o/r.git')['message'] ?? '';
        $this->assertSame(
            TestNetwork::private(25) . ' is an address this engine does not fetch from. Set EGRESS_ALLOW_PRIVATE=true to allow a private address.',
            $private,
        );

        $loopback = RepositoryAddress::problem('http://' . TestNetwork::LOOPBACK . ':2011/o/r.git')['message'] ?? '';
        $this->assertStringStartsWith(TestNetwork::LOOPBACK . ' is an address this engine does not fetch from. No setting allows it', $loopback);
        $this->assertStringNotContainsString('EGRESS_ALLOW_PRIVATE', $loopback);
    }

    public function test_a_bracketed_ipv6_scp_remote_yields_its_host_and_is_refused(): void
    {
        $this->assertSame('::1', RepositoryAddress::host('git@[::1]:x/y.git'));
        $this->assertTrue(RepositoryAddress::refused('git@[::1]:x/y.git'));
        $this->assertTrue(RepositoryAddress::refused('git@[fd00::1]:x/y.git'));
    }

    /** What the operator lets core fetch from opens nothing to a project's own container. */
    public function test_a_host_with_private_addresses_only_is_out_of_a_containers_reach_whatever_core_may_fetch(): void
    {
        OutboundUrl::setPolicyForTests(true, ['git.internal']);
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::private(5), 'fd00::1']);

        foreach (['https://git.internal/o/r.git', 'git@git.internal:o/r.git', 'https://'.TestNetwork::private(5).'/o/r.git'] as $repo) {
            $this->assertStringContainsString('private network', (string) RepositoryAddress::containerRefusal($repo), $repo);
        }
    }

    public function test_a_host_a_container_may_reach_is_not_refused(): void
    {
        $own = TestNetwork::private(9);
        Setting::setRuntimeSettings(['default_ipv4' => $own, 'default_ipv6' => '']);
        OutboundUrl::setResolverForTests(static fn (string $host): array => match ($host) {
            'public.example' => [TestNetwork::routable(4)],
            'split.example' => [TestNetwork::private(5), TestNetwork::routable(4)],
            'self.example' => [$own],
            default => [],
        });

        foreach (['public.example', 'split.example', 'self.example', 'unresolved.example'] as $host) {
            $this->assertNull(RepositoryAddress::containerRefusal("https://{$host}/o/r.git"), $host);
        }
        $this->assertNull(RepositoryAddress::containerRefusal('/srv/git/repo.git'));
    }
}
