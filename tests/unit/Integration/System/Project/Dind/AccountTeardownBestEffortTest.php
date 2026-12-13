<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\Engine\AccountStorage;
use App\Lib\Deploy\Engine\ContainerEngine;
use App\Lib\Deploy\Engine\EngineAccount;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountTeardown;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Deleting an account goes through every host cleanup whatever fails on the way, and leaves a warning for each one
 * that did.
 */
class AccountTeardownBestEffortTest extends TestCase
{
    private const USERNAME = 'teardown';

    /** @var list<list<string>> */
    private array $execs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    public function test_every_failing_host_cleanup_is_logged_and_the_rest_still_run(): void
    {
        (new AccountTeardown($this->dind()))->delete();

        $this->assertSame([['purge', 'store'], ['purge', 'host-cache']], $this->execs);
        $this->assertWarned('Could not purge host Docker cache for '.self::USERNAME.': store refused');
        $this->assertWarned('Could not purge host Docker cache for '.self::USERNAME.': purge refused');
    }

    private function assertWarned(string $message): void
    {
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $logged): bool => $logged === $message)->atLeast()->once();
    }

    private function dind(): Dind
    {
        $system = $this->createStub(System::class);
        $system->method('exec')->willReturnCallback(function (string|array $cmd): string {
            $argv = array_values((array) $cmd);
            $this->execs[] = $argv;

            return match ($argv) {
                ['purge', 'store'] => throw new \RuntimeException('store refused'),
                ['purge', 'host-cache'] => throw new \RuntimeException('purge refused'),
                default => '',
            };
        });

        $storage = $this->createStub(AccountStorage::class);
        $storage->method('hostCleanupArgvs')->willReturn([['purge', 'store'], ['purge', 'host-cache']]);
        $engine = $this->createStub(ContainerEngine::class);
        $engine->method('storage')->willReturn($storage);

        $dind = $this->createStub(Dind::class);
        $dind->method('username')->willReturn(self::USERNAME);
        $dind->method('system')->willReturn($system);
        $dind->method('engine')->willReturn($engine);
        $dind->method('engineAccount')->willReturn(new EngineAccount(self::USERNAME, '/home/'.self::USERNAME));

        return $dind;
    }
}
