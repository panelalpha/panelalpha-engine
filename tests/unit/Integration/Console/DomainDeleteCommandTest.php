<?php

namespace Tests\Integration\Console;

use App\Models\Domain;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** `domain:delete` refuses the project's main domain, the address it is renamed through. */
class DomainDeleteCommandTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_deleting_the_main_domain_is_refused(): void
    {
        $user = $this->makeUser('alice');
        $this->makeMainDomain($user, 'alice.example.test');

        $this->artisan('domain:delete alice.example.test --project=alice --force')
            ->expectsOutputToContain('Cannot delete the main domain: change the project\'s main domain instead.')
            ->assertExitCode(1);

        $this->assertSame(1, Domain::query()->count());
    }

    public function test_without_project_the_domain_names_its_own_project(): void
    {
        $user = $this->makeUser('alice');
        $this->makeMainDomain($user, 'alice.example.test');

        $this->artisan('domain:delete alice.example.test --force')
            ->expectsOutputToContain('Cannot delete the main domain: change the project\'s main domain instead.')
            ->assertExitCode(1);
        $this->artisan('domain:delete nosuch.example.test --force')
            ->expectsOutputToContain("Domain 'nosuch.example.test' not found.")
            ->assertExitCode(1);
    }

    public function test_a_domain_of_another_project_is_refused(): void
    {
        $this->makeUser('bob');
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'alice.example.test');

        $this->artisan('domain:delete alice.example.test --project=bob --force')
            ->expectsOutputToContain("Domain 'alice.example.test' not found for project 'bob'.")
            ->assertExitCode(1);
    }
}
