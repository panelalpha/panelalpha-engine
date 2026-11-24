<?php

namespace Tests\Integration\Console;

use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** `apache:mod:enable` and `apache:mod:disable` change Apache modules of PHP hosting projects only. */
class ApacheModCommandsTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->makeUser('dock', ['template' => 'dind']);
    }

    public function test_a_named_container_project_is_refused(): void
    {
        foreach (['apache:mod:enable', 'apache:mod:disable'] as $command) {
            $this->artisan("{$command} headers --project=dock")
                ->expectsOutputToContain("Apache modules are for PHP hosting projects; 'dock' is a container project, which runs no Apache.")
                ->doesntExpectOutputToContain('Mod enabled.')
                ->doesntExpectOutputToContain('Mod disabled.')
                ->assertExitCode(1);
        }
    }

    public function test_all_passes_over_a_container_project_and_says_so(): void
    {
        $this->artisan('apache:mod:enable headers --all')
            ->expectsOutputToContain('  Skipped: a container project runs no Apache.')
            ->doesntExpectOutputToContain('Mod enabled.')
            ->assertExitCode(0);
    }
}
