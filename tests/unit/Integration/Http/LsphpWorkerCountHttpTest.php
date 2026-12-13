<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Project\NewProjectRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A PHP_LSAPI_CHILDREN of 0 or less was saved with 200 and cut the account to one PHP request at a time. */
class LsphpWorkerCountHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_an_update_with_no_workers_is_refused_and_nothing_is_stored(): void
    {
        $this->makeUser('alice', ['template' => 'default', 'lsphp_settings' => 'PHP_LSAPI_CHILDREN=35']);

        $this->putJson('/api/projects/alice', ['lsphp_settings' => "PHP_LSAPI_CHILDREN=-1\nPHP_LSAPI_MAX_REQUESTS=5000"])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lsphp_settings']);

        $this->assertSame('PHP_LSAPI_CHILDREN=35', User::findByUsernameOrFail('alice')->getDetails()['lsphp_settings'] ?? null);
    }

    public function test_a_create_with_no_workers_is_refused(): void
    {
        $rules = ['lsphp_settings' => NewProjectRules::rules('username', null, false)['lsphp_settings']];

        $this->assertTrue(Validator::make(['lsphp_settings' => 'PHP_LSAPI_CHILDREN=0'], $rules)->fails());
        $this->assertFalse(Validator::make(['lsphp_settings' => 'PHP_LSAPI_CHILDREN=35'], $rules)->fails());
    }
}
