<?php

namespace Tests\Integration\System;

use App\Console\Commands\System\RebuildEximConfig;
use App\System;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

/** system:exim:rebuild has to exit non-zero when the rebuild fails. */
class RebuildEximConfigCommandTest extends TestCase
{
    private function stub(?\Throwable $failure = null): void
    {
        $this->app->instance(System::class, new class ($failure) extends System {
            public function __construct(private ?\Throwable $failure)
            {
            }

            public function exim(): \App\System\Services\Exim
            {
                return new class ($this->failure) extends \App\System\Services\Exim {
                    public function __construct(private ?\Throwable $failure)
                    {
                    }

                    public function rebuildEximConfig(): void
                    {
                        if ($this->failure !== null) {
                            throw $this->failure;
                        }
                    }

                    public function rebuildNetworks(): void
                    {
                        if ($this->failure !== null) {
                            throw $this->failure;
                        }
                    }

                    public function refreshSenderMap(): void
                    {
                        if ($this->failure !== null) {
                            throw $this->failure;
                        }
                    }

                    public function refreshSenders(): void
                    {
                        if ($this->failure !== null) {
                            throw $this->failure;
                        }
                    }
                };
            }
        });
    }

    public function test_a_successful_rebuild_exits_zero(): void
    {
        $this->stub();
        $exit = Artisan::call('system:exim:rebuild');

        $this->assertSame(0, $exit);
    }

    public function test_a_failed_rebuild_exits_non_zero_and_prints_the_message(): void
    {
        $this->stub(new \RuntimeException('apply failed'));
        $exit = Artisan::call('system:exim:rebuild');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('apply failed', Artisan::output());
    }

    public function test_a_failed_rebuild_says_why_on_stderr_not_stdout(): void
    {
        $this->stub(new \RuntimeException('apply failed'));
        $command = new RebuildEximConfig;
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);

        $exit = $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertSame(1, $exit);
        $this->assertSame("apply failed\n", $tester->getErrorOutput());
        $this->assertSame('', $tester->getDisplay());
    }

    public function test_the_networks_variant_exits_non_zero_on_failure(): void
    {
        $this->stub(new \RuntimeException('networks failed'));
        $exit = Artisan::call('system:exim:rebuild', ['--networks' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('networks failed', Artisan::output());
    }

    public function test_the_senders_variant_exits_non_zero_on_failure(): void
    {
        $this->stub(new \RuntimeException('senders failed'));
        $exit = Artisan::call('system:exim:rebuild', ['--senders' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('senders failed', Artisan::output());
    }

    public function test_an_error_that_is_not_an_exception_still_exits_non_zero(): void
    {
        // A TypeError is not an \Exception and must not exit 0.
        $this->stub(new \TypeError('bad call'));
        $exit = Artisan::call('system:exim:rebuild');

        $this->assertSame(1, $exit);
    }
}
