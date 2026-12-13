<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A request for a project that does not exist answers 404 before its body is validated, as it does when the body is
 * right.
 */
class MissingProjectBeforeValidationHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_an_ftp_account_for_a_project_that_does_not_exist_is_a_404_whatever_its_body(): void
    {
        $this->postJson('/api/projects/nope999/ftp-accounts', ['user' => 'x', 'domain' => 'a.b', 'password' => '12345678'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Project not found');
    }

    public function test_the_bandwidth_of_a_project_that_does_not_exist_is_a_404_without_a_period(): void
    {
        $this->getJson('/api/projects/nope999/bandwidth')
            ->assertNotFound()
            ->assertJsonPath('message', 'Project not found');
    }

    public function test_a_bad_body_for_a_project_that_exists_is_still_a_422(): void
    {
        $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001], 'shop.test');

        $this->getJson('/api/projects/alice/bandwidth')->assertUnprocessable();
    }
}
