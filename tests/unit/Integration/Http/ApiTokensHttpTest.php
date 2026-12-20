<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use Illuminate\Support\Carbon;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The tokens `pae configure api-tokens` manages, over the API: minted, narrowed, revoked and deleted the same way.
 * What a limited caller may do is in {@see TokenScopeEscalationHttpTest}.
 */
class ApiTokensHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware();
        Carbon::setTestNow('2026-11-16 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_mint_answers_the_plaintext_once_and_the_list_never(): void
    {
        $response = $this->postJson('/api/api-tokens', ['name' => 'deploy-bot', 'expires_in' => '90d']);

        $response->assertStatus(201);
        $this->assertNotEmpty($response->json('data.plain_text_token'));
        $this->assertSame('deploy-bot', $response->json('data.name'));
        $this->assertNull($response->json('data.routes'));
        $this->assertSame('2027-02-14', substr((string) $response->json('data.expires_at'), 0, 10));
        $this->assertSame(['api'], PersonalAccessToken::findOrFail($response->json('data.id'))->abilities);

        $listed = $this->getJson('/api/api-tokens')->assertOk()->json('data');
        $this->assertSame(['deploy-bot'], array_column($listed, 'name'));
        $this->assertArrayNotHasKey('plain_text_token', $listed[0]);
    }

    public function test_mint_takes_a_route_limit_and_a_project_scope(): void
    {
        $this->makeUser('alice');

        $response = $this->postJson('/api/api-tokens', ['name' => 'ci', 'routes' => ['GET /projects'], 'projects' => ['alice']]);

        $response->assertStatus(201);
        $this->assertSame(['GET /projects'], $response->json('data.routes'));
        $this->assertSame(['alice'], $response->json('data.projects'));
    }

    public function test_the_api_list_leaves_out_assistant_tokens_and_keeps_legacy_ones(): void
    {
        $root = Admin::rootAccount();
        $root->createToken('assistant', TokenAbilities::build(api: false, mcp: true));
        $root->createToken('old', ['*']);

        $listed = $this->getJson('/api/api-tokens')->assertOk()->json('data');

        $this->assertSame(['old'], array_column($listed, 'name'));
        $this->assertTrue($listed[0]['legacy']);
    }

    public function test_routes_are_limited_lifted_and_emptied(): void
    {
        $id = $this->postJson('/api/api-tokens', ['name' => 'ci'])->json('data.id');

        $this->putJson("/api/api-tokens/{$id}/routes", ['routes' => ['GET /projects', 'GET /system/info']])
            ->assertOk()->assertJsonPath('data.routes', ['GET /projects', 'GET /system/info']);
        $this->assertSame(['GET /projects', 'GET /system/info'], TokenAbilities::of(PersonalAccessToken::findOrFail($id))->routes());

        $this->putJson("/api/api-tokens/{$id}/routes", ['routes' => null])->assertOk()->assertJsonPath('data.routes', null);
        $this->assertSame(['api'], PersonalAccessToken::findOrFail($id)->abilities);
    }

    /** An empty list would be stored as no route ability at all, which reads back as every operation. */
    public function test_an_empty_route_list_is_refused_rather_than_stored_as_every_operation(): void
    {
        $this->postJson('/api/api-tokens', ['name' => 'x', 'routes' => []])
            ->assertStatus(422)->assertJsonValidationErrors('routes');
        $id = $this->postJson('/api/api-tokens', ['name' => 'ci', 'routes' => ['GET /projects']])->json('data.id');

        $this->putJson("/api/api-tokens/{$id}/routes", ['routes' => []])
            ->assertStatus(422)->assertJsonValidationErrors('routes');

        $this->assertSame(['GET /projects'], TokenAbilities::of(PersonalAccessToken::findOrFail($id))->routes());
        $this->assertCount(1, PersonalAccessToken::all());
    }

    /** A tool call skips route limits, so a legacy token limited here must not keep an unlimited MCP door. */
    public function test_limiting_a_legacy_tokens_routes_keeps_it_to_the_api(): void
    {
        $legacy = Admin::rootAccount()->createToken('old', ['*'])->accessToken;

        $this->putJson("/api/api-tokens/{$legacy->id}/routes", ['routes' => ['GET /projects']])
            ->assertOk()->assertJsonPath('data.routes', ['GET /projects'])->assertJsonPath('data.legacy', false);

        $abilities = TokenAbilities::of(PersonalAccessToken::findOrFail($legacy->id));
        $this->assertTrue($abilities->mayUseApi());
        $this->assertFalse($abilities->mayUseMcp());
        $this->assertSame(['GET /projects'], $abilities->routes());
    }

    public function test_revoke_keeps_the_token_listed_and_delete_removes_it(): void
    {
        $id = $this->postJson('/api/api-tokens', ['name' => 'ci'])->json('data.id');

        $this->putJson("/api/api-tokens/{$id}/revoke")->assertOk()->assertJsonPath('data.revoked_at', fn ($at): bool => $at !== null);
        $this->assertTrue(PersonalAccessToken::findOrFail($id)->isRevoked());

        $this->deleteJson("/api/api-tokens/{$id}")->assertOk()->assertExactJson(['data' => ['id' => $id]]);
        $this->assertNull(PersonalAccessToken::find($id));
    }

    public function test_an_assistant_token_is_not_found_among_the_api_tokens(): void
    {
        $assistant = Admin::rootAccount()->createToken('assistant', TokenAbilities::build(api: false, mcp: true))->accessToken;

        $this->putJson("/api/api-tokens/{$assistant->id}/revoke")->assertStatus(404);
        $this->deleteJson("/api/api-tokens/{$assistant->id}")->assertStatus(404);
        $this->assertNull(PersonalAccessToken::findOrFail($assistant->id)->revoked_at);
    }

    public function test_a_lifetime_past_what_expires_at_can_hold_is_refused(): void
    {
        foreach (['999999999d', '999999999999999s', '99999999999999d', '5000d', '600w'] as $given) {
            $this->postJson('/api/api-tokens', ['name' => 'x', 'expires_in' => $given])
                ->assertStatus(422)->assertJsonValidationErrors('expires_in');
        }
        $this->postJson('/api/mcp-tokens', ['name' => 'x', 'expires_in' => '999999999d'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_in');
        $this->assertSame(0, PersonalAccessToken::count());

        $response = $this->postJson('/api/api-tokens', ['name' => 'long', 'expires_in' => '4000d'])->assertStatus(201);
        $this->assertSame('2037-10-29', substr((string) $response->json('data.expires_at'), 0, 10));
    }

    /** A token whose expires_at equals created_at is already expired: it could never authenticate. */
    public function test_a_lifetime_of_zero_is_refused(): void
    {
        foreach (['0d', '0s', '000w', '0 h'] as $given) {
            $this->postJson('/api/api-tokens', ['name' => 'x', 'expires_in' => $given])
                ->assertStatus(422)->assertJsonValidationErrors('expires_in');
        }
        $this->postJson('/api/mcp-tokens', ['name' => 'x', 'expires_in' => '0d'])
            ->assertStatus(422)->assertJsonValidationErrors('expires_in');
        $this->assertSame(0, PersonalAccessToken::count());

        $this->postJson('/api/api-tokens', ['name' => 'short', 'expires_in' => '01s'])->assertStatus(201);
    }

    /**
     * A field the mint body does not have (`route` for `routes`) is refused, on the API and the MCP tokens alike,
     * and nothing is minted.
     */
    public function test_a_misspelt_limit_is_refused_rather_than_minting_a_token_without_it(): void
    {
        $this->postJson('/api/api-tokens', ['name' => 'typo', 'route' => ['GET /projects']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'route')
            ->assertJsonPath('problems.0.code', 'unknown_field');
        $this->postJson('/api/api-tokens', ['name' => 'extra', 'routes' => ['GET /projects'], 'unknownfield' => 1])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'unknownfield');
        $this->postJson('/api/mcp-tokens', ['name' => 'typo', 'project' => ['alice']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'project')
            ->assertJsonPath('problems.0.code', 'unknown_field');
        $this->assertSame(0, PersonalAccessToken::count());

        $this->postJson('/api/api-tokens', ['name' => 'ci', 'expires_in' => '90d', 'routes' => ['GET /projects'], 'projects' => null])
            ->assertStatus(201);
        $this->postJson('/api/mcp-tokens', ['name' => 'Codex', 'expires_in' => '90d', 'commands' => null])
            ->assertStatus(201);
    }

    /** A field the routes body does not have is refused, as on the mint, and the routes stay as they were. */
    public function test_an_unknown_field_on_a_routes_change_is_refused_and_nothing_changes(): void
    {
        $id = $this->postJson('/api/api-tokens', ['name' => 'ci', 'routes' => ['GET /system/info']])->json('data.id');

        $this->putJson("/api/api-tokens/{$id}/routes", ['routes' => ['GET /projects'], 'x' => 1])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'x')
            ->assertJsonPath('problems.0.code', 'unknown_field');
        $this->putJson("/api/api-tokens/{$id}/routes", ['route' => ['GET /projects']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'route');

        $this->assertSame(['GET /system/info'], TokenAbilities::of(PersonalAccessToken::findOrFail($id))->routes());
    }

    public function test_bad_input_is_refused(): void
    {
        $this->postJson('/api/api-tokens', [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/api-tokens', ['name' => 'x', 'expires_in' => 'soon'])->assertStatus(422)->assertJsonValidationErrors('expires_in');
        $this->postJson('/api/api-tokens', ['name' => 'x', 'routes' => ['GET /nowhere']])->assertStatus(422)->assertJsonValidationErrors('routes.0');
        $this->postJson('/api/api-tokens', ['name' => 'x', 'projects' => ['nobody']])->assertStatus(422)->assertJsonValidationErrors('projects.0');
        $this->postJson('/api/api-tokens', ['name' => "ci\nbot"])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/mcp-tokens', ['name' => "desk\nlaptop"])->assertStatus(422)->assertJsonValidationErrors('name');

        $id = $this->postJson('/api/api-tokens', ['name' => 'ci'])->json('data.id');
        $this->putJson("/api/api-tokens/{$id}/routes", [])->assertStatus(422)->assertJsonValidationErrors('routes');

        $this->assertCount(1, PersonalAccessToken::all());
    }

    /**
     * 5000 routes held a worker for a minute and ended in a 500, as every element got the whole
     * `in:` list of operations and a `distinct` scan before the size was checked.
     */
    public function test_a_routes_list_is_checked_in_one_pass(): void
    {
        $started = microtime(true);
        $this->postJson('/api/api-tokens', ['name' => 'big', 'routes' => array_fill(0, 5000, 'GET /projects')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('routes');
        $this->postJson('/api/api-tokens', ['name' => 'dup', 'routes' => array_fill(0, 2000, 'GET /projects')])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['routes.1', 'routes.1999'])
            ->assertJsonMissingValidationErrors('routes.0');
        $this->assertLessThan(5.0, microtime(true) - $started);

        $this->postJson('/api/api-tokens', ['name' => 'x', 'routes' => ['GET /projects', 7, 'GET /nowhere']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['routes.1', 'routes.2'])
            ->assertJsonPath('errors', [
                'routes.1' => ['The routes.1 field must be a string.'],
                'routes.2' => ['GET /nowhere is not an operation of this API; write one as its method, a space and its path, as the OpenAPI document lists it.'],
            ]);
        $id = $this->postJson('/api/api-tokens', ['name' => 'ci'])->json('data.id');
        $this->putJson("/api/api-tokens/{$id}/routes", ['routes' => array_fill(0, 5000, 'GET /projects')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('routes');
        $this->putJson("/api/api-tokens/{$id}/routes", ['routes' => ['GET /projects', 'GET /projects']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('routes.1');

        $this->assertCount(1, PersonalAccessToken::all());
    }

    /** 10 000 `projects` ran one `exists` query each before the list's size was checked. */
    public function test_a_projects_list_is_checked_in_one_pass(): void
    {
        $started = microtime(true);
        $this->postJson('/api/api-tokens', ['name' => 'big', 'projects' => array_fill(0, 10000, 'nope')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('projects')
            ->assertJsonMissingValidationErrors('projects.0');
        $this->assertLessThan(5.0, microtime(true) - $started);

        $this->postJson('/api/api-tokens', ['name' => 'x', 'projects' => ['nobody', 7]])
            ->assertStatus(422)
            ->assertJsonPath('errors', [
                'projects.0' => ['The selected projects.0 is invalid.'],
                'projects.1' => ['The projects.1 field must be a string.'],
            ]);
    }

    public function test_an_unlimited_token_may_mint(): void
    {
        $this->actingAsToken(TokenAbilities::build(api: true, mcp: false));

        $this->postJson('/api/api-tokens', ['name' => 'next'])->assertStatus(201);
    }

    /** @param  list<string>  $abilities */
    private function actingAsToken(array $abilities): void
    {
        $admin = Admin::rootAccount();
        $token = $admin->createToken('caller', $abilities)->accessToken;
        $this->actingAs($admin->withAccessToken($token));
    }
}
