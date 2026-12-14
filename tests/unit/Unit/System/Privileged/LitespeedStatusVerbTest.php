<?php

namespace Tests\Unit\System\Privileged;

use App\System\Privileged;
use PHPUnit\Framework\TestCase;

/** A reload asks lswsctrl whether litespeed runs afterwards, in either container it can run in. */
class LitespeedStatusVerbTest extends TestCase
{
    public function test_status_is_a_verb_of_both_litespeed_controls(): void
    {
        $services = Privileged::engineServices('/opt/panelalpha/docker-compose.yml');

        $front = $services->litespeedControl('status');
        $backend = $services->phpServerLitespeedControl('status');

        $this->assertSame('status', end($front));
        $this->assertSame('status', end($backend));
    }
}
