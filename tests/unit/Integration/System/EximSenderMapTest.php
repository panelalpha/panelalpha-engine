<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project\Settings;
use App\System\Services\Exim;
use Symfony\Component\Process\Process;
use Tests\Support\EximSenderAcl;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The relay decides from this map which sender a project may use: its own domains, aliases and the extra domains it is
 * allowed, at the address its account container sends from, and never the names reserved for the server and the panel.
 */
class EximSenderMapTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    /** @var array<string, string> container name => the networks Docker reports for it */
    private array $containers = [];

    /** @var array<string, list<string>> domain => the addresses its A and AAAA records name */
    private array $dns = [];

    /** @var list<string> the domains DNS was asked about */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->tmpRoot = sys_get_temp_dir() . '/pa-exim-map-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/config/exim', 0777, true);
        mkdir($this->tmpRoot . '/templates/config', 0777, true);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_the_map_names_the_server_the_reserved_names_and_every_domain_and_alias_of_a_running_project(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->makeMainDomain($alice, 'alice.example');
        $this->addAlias($alice, 'shop.example', 'www.shop.example');
        $bob = $this->makeUser('bob');
        $this->makeMainDomain($bob, 'bob.example');
        $this->makeUser('carol');
        $this->container('alice', TestNetwork::container(17));
        $this->container('bob', TestNetwork::container(18));
        Setting::set('default_ipv4', TestNetwork::public(10));
        $name = $this->serverName();

        $map = $this->exim()->senderMap();

        $this->assertSame("server {$name}\n"
            . "reserved {$name}\n"
            . TestNetwork::container(17) . " project\n"
            . TestNetwork::container(17) . "/domains alice.example : shop.example : www.shop.example\n"
            . TestNetwork::container(18) . " project\n"
            . TestNetwork::container(18) . "/domains bob.example\n", $map);
        $this->assertSame([], $this->asked, 'a project\'s own domain is its sender wherever its DNS points');
    }

    /**
     * A project sends only from its own domains: the server's name, the panel's domain, a foreign domain and a shared
     * PanelAlpha name are refused, whatever domains the project attached, while the panel keeps its address.
     */
    public function test_a_project_can_never_send_as_the_panels_own_address(): void
    {
        Setting::set('default_ipv4', TestNetwork::public(10));
        $name = $this->serverName();
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->addAlias($alice, 'shop.example', 'www.shop.example');
        $this->makeMainDomain($alice, $name);
        $this->tunnelled($alice, $this->makeMainDomain($alice, 'shop-ab12.panelalpha.online'));
        $panel = $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->makeMainDomain($panel, 'panel.host.example');
        $this->container('alice', TestNetwork::container(17));
        $this->container('panel', TestNetwork::container(20));
        $this->pointHere('panel.host.example');
        $exim = $this->exim();
        $map = $exim->senderMap();
        $site = TestNetwork::container(17);

        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, "noreply@{$name}", "noreply@{$name}"), 'the panel\'s noreply');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'wordpress@shop.example', "noreply@{$name}"), 'a From at the server\'s name');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, "bounce@{$name}", 'wordpress@shop.example'), 'an envelope at the server\'s name');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'x@panel.host.example', 'x@panel.host.example'), 'the panel\'s domain');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'boss@victim.example', 'boss@victim.example'), 'a foreign domain');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'a@shop-ab12.panelalpha.online', 'a@shop-ab12.panelalpha.online'), 'a shared zone');
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, $site, 'wordpress@shop.example', 'wordpress@shop.example'), 'its own domain');
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, $site, 'a@www.shop.example', 'a@www.shop.example'), 'its own alias');
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, $site, 'news@mail.shop.example', 'news@mail.shop.example'), 'a subdomain of its own');
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, TestNetwork::container(20), "noreply@{$name}", "noreply@{$name}"), 'the panel keeps its own address');

        $this->assertSame(
            (string) file_get_contents(dirname(__DIR__, 4) . '/templates/config/exim/panelalpha/acl-data'),
            $exim->senderAcl(),
            'the shipped ACL is the one the engine writes'
        );
        $this->assertStringContainsString("  deny\n", $exim->senderAcl());
        $this->assertStringContainsString('    message = ' . Exim::SENDER_REFUSAL . "\n", $exim->senderAcl());
        $this->assertStringContainsString(
            'CHECK_DATA_LOCAL_ACL_FILE = /etc/exim4/panelalpha/' . Exim::SENDER_ACL_FILE . "\n",
            (string) file_get_contents(dirname(__DIR__, 4) . '/templates/config/exim/main.conf')
        );
    }

    /** `mail.sender_domains_extra` lets one project send from a domain it does not host, and from nothing else. */
    public function test_an_extra_sender_domain_is_accepted_and_any_other_still_refused(): void
    {
        Setting::set('default_ipv4', TestNetwork::public(10));
        $alice = $this->makeUser('alice', [Settings::DETAIL_MAIL_SENDER_DOMAINS_EXTRA => ['brand.example']]);
        $this->makeMainDomain($alice, 'shop.example');
        $bob = $this->makeUser('bob');
        $this->makeMainDomain($bob, 'bob.example');
        $this->container('alice', TestNetwork::container(17));
        $this->container('bob', TestNetwork::container(18));

        $map = $this->exim()->senderMap();

        $this->assertStringContainsString(TestNetwork::container(17) . "/domains shop.example : brand.example\n", $map);
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, TestNetwork::container(17), 'news@brand.example', 'news@brand.example'));
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, TestNetwork::container(17), 'a@mail.brand.example', 'a@mail.brand.example'));
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, TestNetwork::container(17), 'a@shop.example', 'a@shop.example'));
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, TestNetwork::container(17), 'a@victim.example', 'a@victim.example'));
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, TestNetwork::container(17), 'a@brand.example', 'boss@victim.example'));
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, TestNetwork::container(18), 'a@brand.example', 'a@brand.example'), 'only the project it was given to');
    }

    /** `mail.any_sender` lifts the own-domain rule, never the names reserved for the server and the panel. */
    public function test_any_sender_accepts_a_foreign_domain_but_never_the_panels_noreply(): void
    {
        Setting::set('default_ipv4', TestNetwork::public(10));
        $name = $this->serverName();
        $alice = $this->makeUser('alice', [
            Settings::DETAIL_MAIL_ANY_SENDER => true,
            Settings::DETAIL_MAIL_SENDER_DOMAINS_EXTRA => ['panel.host.example', $name],
        ]);
        $this->makeMainDomain($alice, 'shop.example');
        $panel = $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->makeMainDomain($panel, 'panel.host.example');
        $this->container('alice', TestNetwork::container(17));
        $this->container('panel', TestNetwork::container(20));
        $this->pointHere('panel.host.example');
        $site = TestNetwork::container(17);

        $map = $this->exim()->senderMap();

        $this->assertStringContainsString("{$site}/any yes\n", $map);
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($map, $site, 'boss@victim.example', 'boss@victim.example'), 'a foreign domain');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, "noreply@{$name}", "noreply@{$name}"), 'the panel\'s noreply');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'boss@victim.example', "noreply@{$name}"), 'a From at the server\'s name');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'x@panel.host.example', 'x@panel.host.example'), 'the panel\'s domain, though listed as extra');
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($map, $site, 'a@x-1.panelalpha.online', 'a@x-1.panelalpha.online'), 'a shared zone');
    }

    /** The map lags a project's start by up to a minute: its mail waits for the next refresh instead of bouncing. */
    public function test_a_sender_the_map_does_not_know_yet_is_deferred_not_refused(): void
    {
        Setting::set('default_ipv4', TestNetwork::public(10));
        $this->makeMainDomain($this->makeUser('alice'), 'shop.example');
        $exim = $this->exim();
        $acl = $exim->senderAcl();

        $this->assertSame(EximSenderAcl::DEFER, EximSenderAcl::verdict($exim->senderMap(), TestNetwork::container(17), 'a@shop.example', 'a@shop.example'));
        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($exim->senderMap(), TestNetwork::LOOPBACK, 'a@victim.example', 'a@victim.example'), 'the engine\'s own');
        $this->assertStringStartsWith("# Written by the engine: a project's mail leaves only from its own domains.\n  defer\n", $acl);
        $this->assertStringContainsString('    message = ' . Exim::SENDER_UNKNOWN . "\n  deny\n", $acl);
    }

    /** An account that is down lends its address to no one: the next container Docker starts there must not inherit it. */
    public function test_a_project_whose_container_is_not_running_gets_no_line(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        Setting::set('default_ipv4', TestNetwork::public(10));
        $name = $this->serverName();

        $this->assertSame("server {$name}\nreserved {$name}\n", $this->exim()->senderMap());
    }

    /** A sender domain is not case sensitive, and the ACL lowercases what it compares. */
    public function test_a_domain_is_written_lowercase(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'Shop.Example');
        $this->container('alice', TestNetwork::container(17));
        Setting::set('default_ipv4', TestNetwork::public(10));

        $this->assertStringContainsString(TestNetwork::container(17) . "/domains shop.example\n", $this->exim()->senderMap());
    }

    public function test_the_server_name_is_the_configured_sending_domain_the_certificate_name_then_the_address_zone(): void
    {
        $this->makeUser('alice');
        Setting::set('default_ipv4', TestNetwork::public(10));

        $this->assertSame('mail.host.example', $this->exim(['sender_domain' => 'Mail.Host.Example'])->senderName());

        Setting::set('cert_domain', 'panel.host.example');
        $this->assertSame('panel.host.example', $this->exim()->senderName());

        Setting::set('cert_domain', '');
        $this->assertSame($this->serverName(), $this->exim()->senderName());
    }

    /** Nothing to name the server with is no name at all: the rule then falls back to the reserved name. */
    public function test_no_sending_domain_no_certificate_and_no_address_names_nothing(): void
    {
        $this->makeMainDomain($this->makeUser('alice'), 'shop.example');
        Setting::set('cert_domain', '');
        Setting::set('default_ipv4', '');

        $this->assertSame('', $this->exim()->senderName());
        $this->assertSame('', $this->exim()->senderMap());
    }

    public function test_refresh_writes_the_map_and_creates_its_directory(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->container('alice', TestNetwork::container(17));
        Setting::set('default_ipv4', TestNetwork::public(10));
        $exim = $this->exim(['sender_domain' => 'mail.host.example']);

        $exim->refreshSenderMap();

        $path = $this->tmpRoot . '/' . Exim::SENDER_MAP_DIR . '/' . Exim::SENDER_MAP_FILE;
        $this->assertSame("server mail.host.example\n"
            . "reserved mail.host.example\n"
            . TestNetwork::container(17) . " project\n"
            . TestNetwork::container(17) . "/domains shop.example\n", file_get_contents($path));
    }

    /** Exim's ACL and rewrite open the map as Debian-exim: one only root can read refuses every message. */
    public function test_the_map_is_written_readable_by_exim_over_an_owner_only_one(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->container('alice', TestNetwork::container(17));
        Setting::set('default_ipv4', TestNetwork::public(10));
        $path = $this->tmpRoot . '/' . Exim::SENDER_MAP_DIR . '/' . Exim::SENDER_MAP_FILE;
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, "server old.example\n");
        chmod($path, 0600);

        $this->exim(['sender_domain' => 'mail.host.example'])->refreshSenderMap();

        clearstatcache();
        $this->assertStringStartsWith("server mail.host.example\n", (string) file_get_contents($path));
        $this->assertSame(0644, fileperms($path) & 0777);
    }

    /**
     * A system project is held by the rewrite rule instead: it keeps its sender only on a domain shown to be this
     * server's.
     */
    public function test_a_system_projects_domain_that_does_not_resolve_here_gets_no_line(): void
    {
        $panel = $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->makeMainDomain($panel, 'panel.host.example');
        $this->makeMainDomain($panel, 'bank-example.com');
        $this->container('panel', TestNetwork::container(20));
        Setting::set('default_ipv4', TestNetwork::public(10));
        $this->pointHere('panel.host.example');
        $this->dns['bank-example.com'] = [TestNetwork::public2(80)];

        $map = $this->exim()->senderMap();

        $this->assertStringContainsString(TestNetwork::container(20) . " system\n", $map);
        $this->assertStringContainsString(TestNetwork::container(20) . "/domains panel.host.example\n", $map);
        $this->assertStringContainsString('reserved ' . $this->serverName() . " : bank-example.com : panel.host.example\n", $map);
    }

    /** A name under the operator's own base domain is the operator's, and a project there sends from it. */
    public function test_a_domain_below_the_sites_base_domain_is_listed_without_asking_dns(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'alice.sites.host.example');
        $this->container('alice', TestNetwork::container(17));
        Setting::set('default_ipv4', TestNetwork::public(10));
        Setting::set('default_wildcard_domain', 'sites.host.example');

        $map = $this->exim()->senderMap();

        $this->assertStringContainsString(TestNetwork::container(17) . "/domains alice.sites.host.example\n", $map);
        $this->assertSame([], $this->asked);
    }

    /** Many unrelated servers send under panelalpha.online and panelalpha.direct: no project sends from there. */
    public function test_a_shared_zone_name_is_never_a_projects_sender_even_while_its_tunnel_holds_it(): void
    {
        $alice = $this->makeUser('alice');
        $this->tunnelled($alice, $this->makeMainDomain($alice, 'shop-ab12.panelalpha.online'));
        $this->makeMainDomain($alice, '10-0-0-1.panelalpha.direct');
        $this->container('alice', TestNetwork::container(17));
        Setting::set('default_ipv4', TestNetwork::public(10));

        $map = $this->exim()->senderMap();

        $this->assertStringNotContainsString('shop-ab12', $map);
        $this->assertStringNotContainsString('10-0-0-1', $map);
        $this->assertStringContainsString(TestNetwork::container(17) . " project\n", $map);
    }

    /** The map is rewritten every minute; a system project's domain is asked of DNS once in {@see Exim::SENDER_DNS_TTL_SECONDS}. */
    public function test_a_domains_dns_answer_is_reused_between_refreshes(): void
    {
        $panel = $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->makeMainDomain($panel, 'panel.host.example');
        $this->container('panel', TestNetwork::container(20));
        Setting::set('default_ipv4', TestNetwork::public(10));
        $this->pointHere('panel.host.example');

        $this->exim()->senderMap();
        $this->exim()->senderMap();

        $this->assertSame(['panel.host.example'], $this->asked);
    }

    /** The map is keyed by the address the account container sends from. */
    public function test_the_address_is_the_accounts_own_ip_on_the_tenant_network(): void
    {
        $address = TestNetwork::container(17);

        $this->assertSame($address, Exim::senderAddress(json_encode([
            'bridge' => ['IPAddress' => TestNetwork::container(2)],
            'pash-tenants' => ['IPAddress' => $address, 'IPPrefixLen' => 16],
        ])));
        $this->assertSame($address, Exim::senderAddress(json_encode([
            'pash-default-network' => ['IPAddress' => $address],
        ])));
        $this->assertSame($address, Exim::senderAddress(json_encode([
            'something-else' => ['IPAddress' => $address],
        ])));
        $this->assertSame(TestNetwork::container(2), Exim::senderAddress(json_encode([
            'bridge' => ['IPAddress' => TestNetwork::container(2)],
            'pash-tenants' => ['IPAddress' => '', 'IPPrefixLen' => 16],
        ])));
        $this->assertNull(Exim::senderAddress(json_encode([
            'host' => ['IPAddress' => ''],
            'none' => ['IPAddress' => '2001:db8::5'],
        ])));
        $this->assertNull(Exim::senderAddress('not json'));
    }

    private function serverName(): string
    {
        return str_replace('.', '-', TestNetwork::public(10)) . '.panelalpha.direct';
    }

    private function tunnelled(User $user, Domain $domain): void
    {
        Tunnel::create([
            'domain_id' => $domain->id,
            'user_id' => $user->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => $domain->domain,
            'details' => [],
        ]);
    }

    private function pointHere(string ...$domains): void
    {
        foreach ($domains as $domain) {
            $this->dns[$domain] = [TestNetwork::public(10)];
        }
    }

    private function addAlias(User $user, string $domain, string $alias): void
    {
        $model = $user->domains()->where('domain', $domain)->firstOrFail();
        $model->addAlias($alias);
        $model->save();
    }

    private function container(string $account, string $address): void
    {
        $this->containers[$account] = json_encode([
            'bridge' => ['IPAddress' => TestNetwork::container(2)],
            'pash-tenants' => ['IPAddress' => $address, 'IPPrefixLen' => 16],
        ]);
    }

    /** @param array<string, string> $config */
    private function exim(array $config = []): Exim
    {
        $resolve = function (string $domain): array {
            $this->asked[] = $domain;

            return $this->dns[$domain] ?? [];
        };

        return new class ($this->system(), $config, $resolve) extends Exim {
            /** @param array<string, string> $config */
            public function __construct(System $system, private array $config, private \Closure $resolve)
            {
                parent::__construct($system);
            }

            protected function networkAddresses(string $network): array
            {
                return [];
            }

            protected function resolveAddresses(string $domain): array
            {
                return ($this->resolve)($domain);
            }

            protected function eximConfig(): array
            {
                return array_merge([
                    'smarthost_provider' => '',
                    'sender_domain' => '',
                    'smtp_implicit_tls' => '',
                ], $this->config);
            }
        };
    }

    private function system(): System
    {
        return new class ($this->tmpRoot, $this->containers) extends System {
            /** @param array<string, string> $containers */
            public function __construct(private string $engineRoot, private array $containers)
            {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function composeFilePath(): string
            {
                return $this->engineRoot . '/docker-compose.yml';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = (array) $cmd;
                $account = (string) end($argv);
                $networks = $this->containers[$account] ?? null;

                return new class ($networks) extends Process {
                    public function __construct(private ?string $networks)
                    {
                        parent::__construct(['true']);
                    }

                    public function getOutput(): string
                    {
                        return $this->networks ?? '';
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }

                    public function getExitCode(): ?int
                    {
                        return $this->networks === null ? 1 : 0;
                    }
                };
            }

            public function filesystem(): Filesystem
            {
                return new class ($this) extends Filesystem {
                    public function __construct(private System $recording)
                    {
                        parent::__construct($recording);
                    }

                    public function fileGetContents(string $path): string
                    {
                        $contents = file_get_contents($path);
                        if ($contents === false) {
                            throw new \RuntimeException("Cannot read {$path}");
                        }

                        return $contents;
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }

                    public function makeDirWithParents(string $target, ?string $chown = null): void
                    {
                        if (! is_dir($target)) {
                            mkdir($target, 0777, true);
                        }
                    }

                    /** As the real one does: an owner-only staged copy, given $chmod, renamed over $path. */
                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        $staged = $path . '.tmp-staged';
                        $this->filePutContents($staged, $contents);
                        chmod($staged, $chmod !== null ? (int) octdec($chmod) : 0600);
                        rename($staged, $path);
                    }

                    public function filePutContents(
                        string $path,
                        string $contents,
                        ?string $chown = null,
                        ?string $chmod = null
                    ): void {
                        $dir = dirname($path);
                        if (! is_dir($dir)) {
                            mkdir($dir, 0777, true);
                        }
                        file_put_contents($path, $contents);
                    }
                };
            }
        };
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            is_dir($full) ? $this->removeTree($full) : unlink($full);
        }
        rmdir($path);
    }
}
