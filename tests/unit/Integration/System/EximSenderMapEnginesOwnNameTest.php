<?php

namespace Tests\Integration\System;

use App\Models\Setting;
use App\System;
use App\System\Services\Exim;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Attaching a domain checks only its format, and the names the engine itself sends as point at this server. A project
 * that attached one of them must not get it as its sender: the relay would then pass its mail as the engine's own.
 */
class EximSenderMapEnginesOwnNameTest extends TestCase
{
    use InMemoryDatabase;

    /** @var array<string, list<string>> domain => the addresses its A and AAAA records name */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::set('default_ipv4', TestNetwork::public(10));
        Setting::set('cert_domain', '');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_the_address_zone_name_the_engine_sends_as_is_not_a_projects_sender(): void
    {
        $name = str_replace('.', '-', TestNetwork::public(10)) . '.panelalpha.direct';
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->makeMainDomain($alice, strtoupper($name));
        $this->pointHere('shop.example', $name);

        $exim = $this->exim();
        $lines = $this->linesOf($exim->senderMap(), TestNetwork::container(17));

        $this->assertSame($name, $exim->senderName());
        $this->assertNotSame([], preg_grep('/\bshop\.example\b/', $lines), 'the project keeps its own domain');
        $this->assertSame([], preg_grep('/' . preg_quote($name, '/') . '/i', $lines));
    }

    public function test_the_certificate_name_the_engine_sends_as_is_not_a_projects_sender(): void
    {
        Setting::set('cert_domain', 'panel.host.example');
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->makeMainDomain($alice, 'panel.host.example');
        $this->pointHere('shop.example', 'panel.host.example');

        $exim = $this->exim();
        $lines = $this->linesOf($exim->senderMap(), TestNetwork::container(17));

        $this->assertSame('panel.host.example', $exim->senderName());
        $this->assertNotSame([], preg_grep('/\bshop\.example\b/', $lines), 'the project keeps its own domain');
        $this->assertSame([], preg_grep('/(^|[\/ ])panel\.host\.example\b/', $lines));
    }

    /**
     * The map's lines for one address, whatever their form.
     *
     * @return list<string>
     */
    private function linesOf(string $map, string $address): array
    {
        return array_values(array_filter(
            explode("\n", $map),
            static fn (string $line): bool => str_starts_with($line, $address . '/') || str_starts_with($line, $address . ' ')
        ));
    }

    private function pointHere(string ...$domains): void
    {
        foreach ($domains as $domain) {
            $this->dns[$domain] = [TestNetwork::public(10)];
        }
    }

    private function exim(): Exim
    {
        $dns = $this->dns;
        $system = new class extends System {
            public function __construct()
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = (array) $cmd;
                $networks = end($argv) === 'alice' ? json_encode([
                    'pash-tenants' => ['IPAddress' => TestNetwork::container(17), 'IPPrefixLen' => 16],
                ]) : null;

                return new class ($networks) extends Process {
                    public function __construct(private string|false|null $networks)
                    {
                        parent::__construct(['true']);
                    }

                    public function getOutput(): string
                    {
                        return (string) $this->networks;
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }

                    public function getExitCode(): ?int
                    {
                        return is_string($this->networks) ? 0 : 1;
                    }
                };
            }
        };

        return new class ($system, $dns) extends Exim {
            /** @param array<string, list<string>> $dns */
            public function __construct(System $system, private array $dns)
            {
                parent::__construct($system);
            }

            protected function networkAddresses(string $network): array
            {
                return [];
            }

            protected function resolveAddresses(string $domain): array
            {
                return $this->dns[strtolower($domain)] ?? [];
            }

            protected function eximConfig(): array
            {
                return ['smarthost_provider' => '', 'sender_domain' => '', 'smtp_implicit_tls' => ''];
            }
        };
    }
}
