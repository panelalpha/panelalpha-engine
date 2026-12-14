<?php

namespace Tests\Integration\System\Project;

use PHPUnit\Framework\TestCase;
use Tests\Support\DindDaemonWaitFixtures;

/**
 * A DinD account has two things to wait for: the account container, and the nested `dockerd`, whose socket appears
 * 5-6s after the container starts. `awaitReady()` waits for the socket, so the first inner `docker compose` of a
 * staging copy (`Projects::copy()`) does not fail on a missing docker.sock.
 */
class DindDaemonWaitTest extends TestCase
{
    use DindDaemonWaitFixtures;

    public function test_it_returns_as_soon_as_the_daemon_answers(): void
    {
        $state = $this->probe([true]);
        $this->dind($state)->awaitReady(tries: 5, intervalSeconds: 0);

        $this->assertSame(1, $state->probes, 'a daemon that is already up must cost one probe, not a sleep');
    }

    public function test_it_waits_for_a_daemon_that_is_not_up_yet(): void
    {
        $state = $this->probe([false, false, true]);
        $this->dind($state)->awaitReady(tries: 5, intervalSeconds: 0);

        $this->assertSame(3, $state->probes, 'the socket is absent for the first seconds after a container starts');
    }

    /**
     * Not `test -S`: the socket file exists before the daemon behind it can serve a request.
     */
    public function test_the_probe_is_a_request_to_the_account_s_daemon(): void
    {
        $state = $this->probe([true]);
        $this->dind($state)->awaitReady(tries: 1, intervalSeconds: 0);

        $this->assertSame(['pa-root account-docker.ping -- test'], $state->commands);
    }
}
