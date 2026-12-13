<?php

namespace Tests\Unit\Deploy\Dind;

use PHPUnit\Framework\TestCase;
use Tests\Support\HostCompileOwnImageFixtures;

/**
 * A build runs its image by name on the account's daemon, so one of ours is
 * built on the host and carried into the account first; when it cannot be,
 * the deploy fails naming that base.
 */
class HostCompileOwnImageTest extends TestCase
{
    use HostCompileOwnImageFixtures;

    public function test_one_the_host_cannot_get_fails_the_build_naming_the_base(): void
    {
        $failure = '';
        try {
            $this->build([self::OURS], false);
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }

        $this->assertStringStartsWith('The image '.self::OURS.' could not be built on this server or carried into the account', $failure);
        $this->assertStringContainsString('the stock python:3.12-slim lacks what is baked into it', $failure);
        $this->assertSame([], $this->containers);
    }
}
