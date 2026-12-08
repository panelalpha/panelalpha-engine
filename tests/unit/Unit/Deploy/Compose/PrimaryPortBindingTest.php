<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\PrimaryPortBinding;
use App\Lib\Deploy\Port\ComposePortScan;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** The detected primary port is published on the service that only exposes it. */
class PrimaryPortBindingTest extends TestCase
{
    public function test_the_port_is_published_on_the_service_that_offers_it_and_no_other(): void
    {
        $compose = ['services' => [
            'x-common' => 'anchor',
            'db' => ['image' => 'postgres:16'],
            'app' => ['image' => 'acme/app', 'expose' => ['8080']],
        ]];

        $bound = PrimaryPortBinding::apply($compose);

        $this->assertSame(8080, $bound['published']);
        $this->assertSame(['8080:8080'], $bound['compose']['services']['app']['ports']);
        $this->assertSame(['image' => 'postgres:16'], $bound['compose']['services']['db']);
        $this->assertSame('anchor', $bound['compose']['services']['x-common']);
    }

    public function test_a_port_the_file_names_is_left_alone(): void
    {
        foreach (['8000:8000', '8080:8000'] as $entry) {
            $bound = PrimaryPortBinding::apply(['services' => ['web' => ['build' => '.', 'ports' => [$entry]]]]);

            $this->assertNull($bound['published'], $entry);
            $this->assertSame([$entry], $bound['compose']['services']['web']['ports'], $entry);
        }
    }

    /**
     * `ports: - "8000"` names only the container port, so Docker publishes it on an ephemeral host port the proxy
     * does not reach: the routed port has to be published on the host port it is named by.
     */
    public function test_a_container_port_only_is_published_on_the_host_port_it_is_routed_to(): void
    {
        foreach ([['8000'], [8000], ['8000/tcp'], [['target' => 8000]]] as $entries) {
            $bound = PrimaryPortBinding::apply(['services' => ['web' => ['build' => '.', 'ports' => $entries]]]);

            $this->assertSame(8000, $bound['published'], json_encode($entries));
            $this->assertContains('8000:8000', array_filter($bound['compose']['services']['web']['ports'], 'is_string'), json_encode($entries));
        }
    }

    public function test_an_unparseable_entry_is_skipped_on_the_way_to_the_one_that_offers_the_port(): void
    {
        $compose = ['services' => ['app' => ['image' => 'acme/app', 'expose' => ['not-a-port', '8080']]]];

        $bound = PrimaryPortBinding::apply($compose);

        $this->assertSame(8080, $bound['published']);
        $this->assertSame(['8080:8080'], $bound['compose']['services']['app']['ports']);
    }

    /**
     * zeroclaw publishes its gateway on loopback through an env-var default. Adding `42617:42617` next to that
     * entry asked Docker to bind one host port twice, and the deploy died with `failed to bind host port
     * the loopback address on 42617: address already in use` on a fresh account.
     */
    public function test_a_loopback_publish_of_the_primary_port_loses_its_address_instead_of_being_published_twice(): void
    {
        $compose = ['services' => ['app' => [
            'image' => 'acme/app',
            'expose' => ['42617'],
            'ports' => ['${HOST_PORT:-'.TestNetwork::LOOPBACK.':42617}:42617'],
        ]]];

        $bound = PrimaryPortBinding::apply($compose);

        $this->assertSame(42617, $bound['published']);
        $this->assertSame(['${HOST_PORT:-42617}:42617'], $bound['compose']['services']['app']['ports']);
        $this->assertSame(42617, ComposePortScan::ofParsed($bound['compose'])['primary'] ?? null);
    }

    public function test_a_literal_loopback_publish_of_the_primary_port_is_freed_the_same_way(): void
    {
        $compose = ['services' => ['app' => [
            'image' => 'acme/app',
            'expose' => ['42617'],
            'ports' => [TestNetwork::LOOPBACK.':42617:42617'],
        ]]];

        $bound = PrimaryPortBinding::apply($compose);

        $this->assertSame(42617, $bound['published']);
        $this->assertSame(['42617:42617'], $bound['compose']['services']['app']['ports']);
    }

    public function test_a_loopback_publish_of_another_port_stays_local_and_the_primary_is_published_apart(): void
    {
        $compose = ['services' => ['app' => [
            'image' => 'acme/app',
            'expose' => ['8080'],
            'ports' => [TestNetwork::LOOPBACK.':9000:9000'],
        ]]];

        $bound = PrimaryPortBinding::apply($compose);

        $this->assertSame(8080, $bound['published']);
        $this->assertSame([TestNetwork::LOOPBACK.':9000:9000', '8080:8080'], $bound['compose']['services']['app']['ports']);
    }
}
