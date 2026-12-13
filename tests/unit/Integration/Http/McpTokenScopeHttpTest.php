<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\Auth;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The panel's half of a project-scoped MCP token: it creates one with the
 * projects the user has, lists it by project, and moves it when a project
 * changes hands.
 */
class McpTokenScopeHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->makeUser('alice');
        $this->makeUser('bob');
    }

    public function test_a_created_token_is_scoped_to_the_projects_it_names(): void
    {
        $created = $this->postJson('/api/mcp-tokens', [
            'name' => 'Connect AI',
            'projects' => ['alice', 'bob'],
        ])->assertStatus(201);

        $this->assertEqualsCanonicalizing(['alice', 'bob'], $created->json('data.projects'));

        $listed = $this->getJson('/api/mcp-tokens?project=alice')->assertStatus(200);

        $this->assertSame([$created->json('data.id')], array_column($listed->json('data'), 'id'));

        $token = PersonalAccessToken::findOrFail($created->json('data.id'));
        $this->assertEqualsCanonicalizing(
            ['mcp', 'project', 'project:alice', 'project:bob'],
            $token->abilities,
        );
    }

    public function test_a_token_without_projects_is_unscoped(): void
    {
        $created = $this->postJson('/api/mcp-tokens', ['name' => 'Free'])->assertStatus(201);

        $this->assertNull($created->json('data.projects'));

        $listed = $this->getJson('/api/mcp-tokens?project=alice')->assertStatus(200);

        $this->assertSame([], $listed->json('data'));
    }

    public function test_an_unknown_project_is_refused(): void
    {
        $this->postJson('/api/mcp-tokens', [
            'name' => 'Connect AI',
            'projects' => ['nobody'],
        ])->assertStatus(422);
    }

    public function test_updating_the_scope_replaces_the_previous_projects(): void
    {
        $created = $this->postJson('/api/mcp-tokens', [
            'name' => 'Connect AI',
            'projects' => ['alice'],
        ])->assertStatus(201);

        $id = $created->json('data.id');

        $updated = $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => ['bob']])
            ->assertStatus(200);

        $this->assertSame(['bob'], $updated->json('data.projects'));
        $this->assertSame([$id], array_column($this->getJson('/api/mcp-tokens?project=bob')->json('data'), 'id'));
        $this->assertSame([], $this->getJson('/api/mcp-tokens?project=alice')->json('data'));
    }

    public function test_an_empty_list_scopes_the_token_to_no_project(): void
    {
        $id = $this->postJson('/api/mcp-tokens', [
            'name' => 'Connect AI',
            'projects' => ['alice'],
        ])->assertStatus(201)->json('data.id');

        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => []])
            ->assertStatus(200)
            ->assertJsonPath('data.projects', []);

        $this->assertSame([], TokenAbilities::of(PersonalAccessToken::findOrFail($id))->projects());
    }

    public function test_the_scope_update_still_needs_the_projects_field(): void
    {
        $id = $this->postJson('/api/mcp-tokens', ['name' => 'Connect AI'])->assertStatus(201)->json('data.id');

        $this->putJson("/api/mcp-tokens/{$id}/projects", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('projects');
    }

    public function test_the_activity_log_can_be_filtered_by_project(): void
    {
        $this->postJson('/api/mcp-activity-logs', [
            'token_name' => 'assistant',
            'project' => 'alice',
            'tool_name' => 'project_get',
            'status' => 'success',
        ])->assertStatus(201);

        $this->postJson('/api/mcp-activity-logs', [
            'token_name' => 'assistant',
            'project' => 'bob',
            'tool_name' => 'project_get',
            'status' => 'success',
        ])->assertStatus(201);

        $filtered = $this->getJson('/api/mcp-activity-logs?project=alice')->assertStatus(200);

        $this->assertSame(['alice'], array_values(array_unique(array_column($filtered->json('data'), 'project'))));
    }

    public function test_a_project_scoped_token_cannot_read_or_write_the_activity_log(): void
    {
        $this->postJson('/api/mcp-activity-logs', [
            'token_name' => 'assistant',
            'project' => 'bob',
            'tool_name' => 'project_get',
            'status' => 'success',
        ])->assertStatus(201);

        $this->actingAsScopedToken('alice');

        $this->getJson('/api/mcp-activity-logs')->assertStatus(403)->assertJsonMissing(['project' => 'bob']);
        $this->getJson('/api/mcp-activity-logs?project=alice')->assertStatus(403);
        $this->postJson('/api/mcp-activity-logs', [
            'token_name' => 'assistant',
            'project' => 'alice',
            'tool_name' => 'project_get',
            'status' => 'success',
        ])->assertStatus(403);
    }

    public function test_a_project_scoped_token_cannot_manage_tokens(): void
    {
        $this->actingAsScopedToken('alice');

        $this->getJson('/api/mcp-tokens')->assertStatus(403);
        $this->postJson('/api/mcp-tokens', ['name' => 'widened'])->assertStatus(403);
        $this->putJson('/api/mcp-tokens/1/revoke')->assertStatus(403);
        $this->putJson('/api/mcp-tokens/1/projects', ['projects' => ['bob']])->assertStatus(403);
        $this->deleteJson('/api/mcp-tokens/1')->assertStatus(403);
    }

    public function test_a_project_scoped_token_cannot_widen_its_own_scope(): void
    {
        $created = $this->postJson('/api/mcp-tokens', [
            'name' => 'Connect AI',
            'projects' => ['alice'],
        ])->assertStatus(201);

        $id = $created->json('data.id');
        $this->actingAsScopedToken('alice', $id);

        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => ['alice', 'bob']])
            ->assertStatus(403);

        $this->assertSame(['alice'], TokenAbilities::of(PersonalAccessToken::findOrFail($id))->projects());
    }

    public function test_a_project_scoped_token_cannot_reach_the_api_tokens(): void
    {
        $this->actingAsScopedToken('alice');

        $this->getJson('/api/api-tokens')->assertStatus(403);
        $this->getJson('/api/api-tokens/operations')->assertStatus(403);
        $this->getJson('/api/api-tokens/openapi')->assertStatus(403);
        $this->postJson('/api/api-tokens', ['name' => 'widened'])->assertStatus(403);
        $this->putJson('/api/api-tokens/1/routes', ['routes' => null])->assertStatus(403);
        $this->putJson('/api/api-tokens/1/revoke')->assertStatus(403);
        $this->deleteJson('/api/api-tokens/1')->assertStatus(403);
    }

    /**
     * 10 000 `commands` held a worker for a minute and ended in a 500, and 10 000 `projects` ran
     * 10 000 queries for a 1.7 MB error bag: every element was checked before the list's size.
     */
    public function test_a_tokens_lists_are_checked_in_one_pass(): void
    {
        $id = $this->postJson('/api/mcp-tokens', ['name' => 'ai', 'projects' => ['alice']])->assertStatus(201)->json('data.id');

        $started = microtime(true);
        $this->postJson('/api/mcp-tokens', ['name' => 'big', 'projects' => array_fill(0, 10000, 'nope')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('projects')
            ->assertJsonMissingValidationErrors('projects.0');
        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => array_fill(0, 10000, 'nope')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('projects')
            ->assertJsonMissingValidationErrors('projects.0');
        $this->putJson("/api/mcp-tokens/{$id}/commands", ['commands' => array_fill(0, 10000, 'project_get')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('commands')
            ->assertJsonMissingValidationErrors('commands.0');
        $this->assertLessThan(5.0, microtime(true) - $started);

        $this->putJson("/api/mcp-tokens/{$id}/commands", ['commands' => ['project_get', 'project_get', 'nope', 7]])
            ->assertStatus(422)
            ->assertJsonPath('errors', [
                'commands.1' => ['The commands.1 field has a duplicate value.'],
                'commands.2' => ['There is no MCP command called nope on this engine.'],
                'commands.3' => ['The commands.3 field must be a string.'],
            ]);
        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => ['ALICE', 'nobody', 7]])
            ->assertStatus(422)
            ->assertJsonPath('errors', [
                'projects.1' => ['The selected projects.1 is invalid.'],
                'projects.2' => ['The projects.2 field must be a string.'],
            ]);
        $this->putJson("/api/mcp-tokens/{$id}/projects", ['projects' => ['ALICE', 'bob']])->assertStatus(200);
        $this->assertEqualsCanonicalizing(['alice', 'bob'], TokenAbilities::of(PersonalAccessToken::findOrFail($id))->projects());
    }

    /** The scope reaches a project in any case, so the filter finds the token in any case too. */
    public function test_the_project_filter_matches_any_case(): void
    {
        $id = $this->postJson('/api/mcp-tokens', ['name' => 'ai', 'projects' => ['alice']])->assertStatus(201)->json('data.id');

        $this->assertSame([$id], array_column($this->getJson('/api/mcp-tokens?project=ALICE')->assertStatus(200)->json('data'), 'id'));
        $this->assertSame([], $this->getJson('/api/mcp-tokens?project=BOB')->assertStatus(200)->json('data'));
    }

    private function actingAsScopedToken(string $project, int $id = 900501): void
    {
        $token = new PersonalAccessToken();
        $token->forceFill([
            'id' => $id,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'scoped',
            'token' => hash('sha256', 'scoped-' . $id),
            'abilities' => TokenAbilities::build(api: true, mcp: true, projects: [$project]),
        ]);

        $admin = new Admin(['name' => 'root']);
        $admin->id = 1;
        $admin->withAccessToken($token);

        Auth::guard('api')->setUser($admin);
        Auth::setUser($admin);
        request()->setUserResolver(fn () => $admin);
    }
}
