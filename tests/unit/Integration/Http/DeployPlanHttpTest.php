<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Plan\DeployOutcome;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The deploy-log API's `plan` block: what the last deploy planned, what it did, and each correction. */
class DeployPlanHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $username = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->username = 'dph'.bin2hex(random_bytes(4));
        $this->makeUser($this->username, ['template' => 'dind']);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->username);
        parent::tearDown();
    }

    public function test_a_finished_deploy_shows_its_plan_and_corrections(): void
    {
        $deploy = DeployLogger::start($this->username);
        DeployOutcome::of($deploy)?->prepared(['strategy' => 'express', 'platform' => 'express', 'runtime' => 'node', 'port_hint' => 3000, 'start_command' => 'npm start'], '/nonexistent', null);
        DeployOutcome::of($deploy)?->listensOn(8080);
        $deploy->finish(DeployLogger::STATUS_SUCCESS);

        $response = $this->getJson("/api/projects/{$this->username}/deploy-log")->assertOk();

        $response->assertJsonPath('data.plan.planned.recipe', 'express');
        $response->assertJsonPath('data.plan.actual.port', 8080);
        $this->assertSame([['kind' => 'port', 'planned' => 3000, 'actual' => 8080]], $response->json('data.plan.corrections'));
    }

    /** `max_bytes` 0 or -5 and `offset` -1 answered a page as if 1024 and 0 had been sent, against the declared minimums. */
    public function test_a_page_bound_below_its_declared_minimum_is_refused(): void
    {
        DeployLogger::start($this->username)->finish(DeployLogger::STATUS_SUCCESS);
        $url = "/api/projects/{$this->username}/deploy-log";

        $this->getJson("{$url}?max_bytes=0")->assertStatus(422)->assertJsonValidationErrors(['max_bytes']);
        $this->getJson("{$url}?max_bytes=-5")->assertStatus(422)->assertJsonValidationErrors(['max_bytes']);
        $this->getJson("{$url}?max_bytes=1023")->assertStatus(422)->assertJsonValidationErrors(['max_bytes']);
        $this->getJson("{$url}?offset=-1")->assertStatus(422)->assertJsonValidationErrors(['offset']);
        $this->getJson("{$url}?offset=abc")->assertStatus(422)->assertJsonValidationErrors(['offset']);
        $this->getJson("{$url}?offset=0&max_bytes=1024")->assertOk();
        $this->getJson($url)->assertOk();
    }

    public function test_a_deploy_that_made_no_plan_shows_none(): void
    {
        DeployLogger::start($this->username)->finish(DeployLogger::STATUS_SUCCESS);

        $this->getJson("/api/projects/{$this->username}/deploy-log")->assertOk()->assertJsonPath('data.plan', null);
    }
}
