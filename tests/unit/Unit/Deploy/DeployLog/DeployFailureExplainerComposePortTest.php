<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * Docker refusing a compose `ports:` entry that is no port (`-1:80`, `65536:80`, `80:abc`): nothing starts, and the
 * deploy says which value to correct instead of Docker's bare `invalid hostPort: -1`. The messages are Docker 29 /
 * Compose v5's, short syntax and long syntax.
 */
class DeployFailureExplainerComposePortTest extends TestCase
{
    /** The deploy log Monitoring reported: a compose file publishing `"-1:80"` next to the port the engine published. */
    public function test_a_negative_host_port_names_the_value_and_the_side(): void
    {
        $output = " Image nginx:alpine Pulling \n Image nginx:alpine Pulled \ninvalid hostPort: -1\n";

        $match = DeployFailureExplainer::match(FailureOutput::select($output), $output);

        $this->assertSame('compose-port-invalid', $match['rule'] ?? null);
        $this->assertSame(
            "Docker refused a `ports:` entry in the project's compose file: `-1` as the host port is not a valid port, so no "
            .'container was started. A port is a number from 1 to 65535, written as `HOST:CONTAINER` (`8080:80`) or as a '
            .'range from low to high (`8000-8010:8000-8010`). Correct that entry, or remove it (the engine publishes the '
            ."application's port itself), and deploy again.",
            $match['message'],
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'host port past 65535' => ['invalid hostPort: 65536', '`65536` as the host port'];
        yield 'reversed host range' => ['invalid hostPort: 8080-8079', '`8080-8079` as the host port'];
        yield 'container port past 65535' => ['invalid containerPort: 65536', '`65536` as the container port'];
        yield 'container port not a number' => ['invalid containerPort: abc', '`abc` as the container port'];
        yield 'long syntax published' => ['Error response from daemon: invalid port specification: "-1"', '`-1` is not'];
        yield 'long syntax target' => ["invalid port '65536': value out of range", '`65536` is not'];
    }

    #[DataProvider('refusals')]
    public function test_every_form_docker_refuses_a_port_in(string $output, string $named): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('compose-port-invalid', $match['rule'] ?? null);
        $this->assertStringContainsString($named, $match['message']);
    }

    /** A port already taken is a different failure, with its own rules. */
    public function test_a_port_in_use_is_not_an_invalid_port(): void
    {
        $output = 'Error response from daemon: failed to set up container networking: driver failed programming external '
            .'connectivity on endpoint web: Bind for '.TestNetwork::ANY.':8080 failed: port is already allocated';

        $this->assertNotSame('compose-port-invalid', DeployFailureExplainer::match($output)['rule'] ?? null);
    }
}
