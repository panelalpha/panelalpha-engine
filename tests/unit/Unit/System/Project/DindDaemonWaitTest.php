<?php

namespace Tests\Unit\System\Project;

use App\System\Project\Dind;
use PHPUnit\Framework\TestCase;
use Tests\Support\DindDaemonWaitFixtures;

/**
 * A DinD account has two things to wait for: the container, and the nested `dockerd`, whose socket appears a few
 * seconds later. `Projects::copy()` reaches its first inner `docker compose` inside that window, so `awaitReady()`
 * must not be an empty no-op.
 */
class DindDaemonWaitTest extends TestCase
{
    use DindDaemonWaitFixtures;

    /** Bounded: the caller's own error is a better message than a hang. */
    public function test_it_gives_up_after_its_tries(): void
    {
        $state = $this->probe([false]);
        $this->dind($state)->awaitReady(tries: 3, intervalSeconds: 0);

        $this->assertSame(3, $state->probes);
    }

    public function test_zero_tries_still_probes_once(): void
    {
        $state = $this->probe([true]);
        $this->dind($state)->awaitReady(tries: 0, intervalSeconds: 0);

        $this->assertSame(1, $state->probes, 'the default of asking at least once must survive a nonsense argument');
    }

    /** The account container being up says nothing about the daemon inside it. */
    public function test_the_wait_is_declared_on_dind_and_not_left_empty(): void
    {
        $method = new \ReflectionMethod(Dind::class, 'awaitReady');

        $this->assertSame(
            Dind::class,
            $method->getDeclaringClass()->getName(),
            'Dind::awaitReady() must be declared on Dind, not inherited as an empty body'
        );

        $lines = file($method->getFileName()) ?: [];
        $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $this->assertStringContainsString('innerDockerIsUp', $body, 'the wait must probe the inner daemon');
        $this->assertStringContainsString('accountDaemon()->answers(', (string) file_get_contents($method->getFileName()), 'the probe is a request, not a socket check');
    }
}
