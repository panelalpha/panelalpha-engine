<?php

namespace Tests\Unit\Deploy\Port;

use App\Lib\Deploy\Port\ComposePortOverlap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * One compose file whose `range` service published 8000-8100 and whose `panelports` service published 8080: Docker
 * started `range`, refused `panelports`, and the failed deploy left half the new stack running.
 */
class ComposePortOverlapTest extends TestCase
{
    public function test_a_range_and_a_port_inside_it_in_two_services_overlap(): void
    {
        $compose = ['services' => [
            'range' => ['image' => 'busybox', 'ports' => ['8000-8100:8000-8100']],
            'flood' => ['image' => 'busybox', 'ports' => ['9000:9000']],
            'panelports' => ['image' => 'nginx', 'ports' => ['8080:80']],
        ]];

        $this->assertSame(
            ['port' => 8080, 'protocol' => 'tcp', 'services' => ['range', 'panelports']],
            ComposePortOverlap::first($compose)
        );
        $this->assertSame(
            "The compose file publishes host port 8080 in both the 'range' and the 'panelports' service, and only one of them can hold it. Publish each host port from one service only, then deploy again.",
            ComposePortOverlap::sentence(8080, 'range', 'panelports')
        );
    }

    /** @return iterable<string, array{0: list<mixed>, 1: list<mixed>}> */
    public static function overlapping(): iterable
    {
        yield 'same short port' => [['8080:80'], ['8080:3000']];
        yield 'wildcard host and a named one' => [[TestNetwork::ANY.':8080:80'], [TestNetwork::private(2).':8080:80']];
        yield 'long syntax range' => [[['target' => 80, 'published' => '8000-8100']], [['target' => 80, 'published' => 8050]]];
        yield 'udp on both' => [['5353:53/udp'], [['target' => 53, 'published' => '5353', 'protocol' => 'udp']]];
    }

    /**
     * @param  list<mixed>  $first
     * @param  list<mixed>  $second
     */
    #[DataProvider('overlapping')]
    public function test_bindings_of_one_host_port_overlap(array $first, array $second): void
    {
        $this->assertNotNull(ComposePortOverlap::first(['services' => ['a' => ['ports' => $first], 'b' => ['ports' => $second]]]));
    }

    /** @return iterable<string, array{0: list<mixed>, 1: list<mixed>}> */
    public static function apart(): iterable
    {
        yield 'different ports' => [['8080:80'], ['8081:80']];
        yield 'tcp and udp' => [['5353:53'], ['5353:53/udp']];
        yield 'two named host addresses' => [[TestNetwork::private(2).':8080:80'], [TestNetwork::private(3).':8080:80']];
        yield 'loopback publishes nothing' => [[TestNetwork::LOOPBACK.':8080:80'], ['8080:80']];
        yield 'bare container ports are ephemeral' => [['80'], ['80']];
        yield 'a variable without a default' => [['${WEB_PORT}:80'], ['${WEB_PORT}:80']];
        yield 'a variable the environment may set' => [['${WEB_PORT:-8080}:80'], ['8080:80']];
        yield 'long syntax variable' => [[['target' => 80, 'published' => '${WEB_PORT:-8080}']], ['8080:80']];
        yield 'long syntax without published' => [[['target' => 80]], [['target' => 80]]];
    }

    /**
     * @param  list<mixed>  $first
     * @param  list<mixed>  $second
     */
    #[DataProvider('apart')]
    public function test_bindings_that_can_both_start_do_not_overlap(array $first, array $second): void
    {
        $this->assertNull(ComposePortOverlap::first(['services' => ['a' => ['ports' => $first], 'b' => ['ports' => $second]]]));
    }

    /** One service listing the same binding twice is Compose's to merge, not this check's. */
    public function test_one_service_is_not_compared_with_itself(): void
    {
        $this->assertNull(ComposePortOverlap::first(['services' => ['web' => ['ports' => ['8080:80', '8080:80']]]]));
    }

    /**
     * The reported failure: `web` ran as two copies publishing 8082. Docker started one, refused the other, and the
     * retry that freed the port recreated the same pair and failed the same way.
     */
    public function test_copies_of_one_service_publishing_a_fixed_port_overlap(): void
    {
        $compose = ['services' => ['web' => ['image' => 'nginx:alpine', 'deploy' => ['replicas' => 2], 'ports' => ['8082:80']]]];

        $this->assertSame(
            ['port' => 8082, 'protocol' => 'tcp', 'services' => ['web', 'web'], 'copies' => 2],
            ComposePortOverlap::first($compose)
        );
        $this->assertSame(
            "The compose file runs 2 copies of the 'web' service, and each would publish host port 8082, which only one of them can hold. Run a service that publishes a fixed host port as one copy (drop its `scale:` or set `deploy.replicas: 1`), then deploy again.",
            ComposePortOverlap::sentence(8082, 'web', 'web', 2)
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function scaledOverlapping(): iterable
    {
        yield 'scale' => [['scale' => 3, 'ports' => ['8080:80']]];
        yield 'replicas as a string' => [['deploy' => ['replicas' => '2'], 'ports' => ['8080:80']]];
        yield 'long syntax' => [['deploy' => ['replicas' => 2], 'ports' => [['target' => 80, 'published' => 8080]]]];
        yield 'a range narrower than the copies' => [['deploy' => ['replicas' => 3], 'ports' => ['8080-8081:80']]];
    }

    /** @param  array<string, mixed>  $service */
    #[DataProvider('scaledOverlapping')]
    public function test_a_scaled_service_with_too_few_host_ports_overlaps(array $service): void
    {
        $this->assertSame(['web', 'web'], ComposePortOverlap::first(['services' => ['web' => $service]])['services'] ?? null);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function scaledApart(): iterable
    {
        yield 'one copy' => [['deploy' => ['replicas' => 1], 'ports' => ['8080:80']]];
        yield 'a range with a port for each copy' => [['deploy' => ['replicas' => 2], 'ports' => ['8080-8081:80']]];
        yield 'ephemeral host ports' => [['deploy' => ['replicas' => 3], 'ports' => ['80']]];
        yield 'loopback publishes nothing' => [['scale' => 2, 'ports' => [TestNetwork::LOOPBACK.':8080:80']]];
        yield 'a count given by a variable' => [['deploy' => ['replicas' => '${WEB_COPIES:-2}'], 'ports' => ['8080:80']]];
        yield 'scaled without ports' => [['deploy' => ['replicas' => 4]]];
    }

    /** @param  array<string, mixed>  $service */
    #[DataProvider('scaledApart')]
    public function test_a_scaled_service_that_can_start_every_copy_does_not_overlap(array $service): void
    {
        $this->assertNull(ComposePortOverlap::first(['services' => ['web' => $service]]));
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function notRunTogether(): iterable
    {
        yield 'variants behind profiles' => [[
            'cpu' => ['profiles' => ['cpu'], 'ports' => ['8080:80']],
            'gpu' => ['profiles' => ['gpu'], 'ports' => ['8080:80']],
        ]];
        yield 'a service behind a profile' => [[
            'web' => ['ports' => ['8080:80']],
            'debug' => ['profiles' => ['debug'], 'ports' => ['8080:80']],
        ]];
        yield 'a migration that has finished' => [[
            'migrate' => ['ports' => ['8080:80']],
            'web' => ['ports' => ['8080:80'], 'depends_on' => ['migrate' => ['condition' => 'service_completed_successfully']]],
        ]];
        yield 'scaled to none' => [[
            'web' => ['ports' => ['8080:80']],
            'spare' => ['deploy' => ['replicas' => 0], 'ports' => ['8080:80']],
        ]];
    }

    /** @param  array<string, mixed>  $services */
    #[DataProvider('notRunTogether')]
    public function test_services_that_do_not_run_at_once_do_not_overlap(array $services): void
    {
        $this->assertNull(ComposePortOverlap::first(['services' => $services]));
    }

    /** A dependency that stays up keeps its port. */
    public function test_a_service_waited_for_until_healthy_overlaps(): void
    {
        $this->assertNotNull(ComposePortOverlap::first(['services' => [
            'api' => ['ports' => ['8080:80']],
            'web' => ['ports' => ['8080:80'], 'depends_on' => ['api' => ['condition' => 'service_healthy']]],
        ]]));
    }
}
