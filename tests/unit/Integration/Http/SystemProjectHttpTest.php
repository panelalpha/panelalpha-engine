<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsureProjectNotProtected;
use App\Http\Requests\ProjectListAllRequest;
use App\Lib\Project\ApiAccess;
use App\Mcp\Tools\ProjectListSummaryTool;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request as McpRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The `system` project setting over HTTP: every token but the project's own
 * finds the project missing, no token lists it, and it is protected.
 */
class SystemProjectHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const OWN_TOKEN_ID = 944401;

    private const OTHER_TOKEN_ID = 944402;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    public function test_no_token_lists_a_system_project(): void
    {
        $system = $this->systemProject();
        $ordinary = $this->project();

        foreach ([self::OTHER_TOKEN_ID, self::OWN_TOKEN_ID] as $tokenId) {
            $this->actingAsToken($tokenId);

            foreach (['/api/projects', '/api/projects/all'] as $uri) {
                $names = array_column($this->getJson($uri)->assertStatus(200)->json('data'), 'username');
                $this->assertContains($ordinary->username, $names, $uri);
                $this->assertNotContains($system->username, $names, $uri);
            }
        }
    }

    public function test_a_full_privilege_token_lists_system_projects_on_request(): void
    {
        $system = $this->systemProject();
        $ordinary = $this->project();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $listed = array_column($this->getJson('/api/projects/all?include_system=1')->assertStatus(200)->json('data'), null, 'username');

        $this->assertTrue($listed[$system->username]['system']);
        $this->assertFalse($listed[$ordinary->username]['system']);
        foreach (['usage', 'disk', 'config'] as $field) {
            $this->assertArrayHasKey($field, $listed[$system->username], $field);
        }
    }

    public function test_include_system_off_lists_what_no_parameter_lists(): void
    {
        $system = $this->systemProject();
        $this->project();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $plain = array_column($this->getJson('/api/projects/all')->assertStatus(200)->json('data'), 'username');

        foreach (['0', 'false'] as $off) {
            $names = array_column($this->getJson("/api/projects/all?include_system={$off}")->assertStatus(200)->json('data'), 'username');
            $this->assertSame($plain, $names, $off);
            $this->assertNotContains($system->username, $names, $off);
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function limitedAbilities(): array
    {
        return [
            'project limit' => [TokenAbilities::build(api: true, mcp: true, projects: ['someone'])],
            'route limit' => [TokenAbilities::build(api: true, mcp: false, routes: ['GET /projects/all'])],
        ];
    }

    /**
     * @param  list<string>  $abilities
     */
    #[DataProvider('limitedAbilities')]
    public function test_a_limited_token_is_refused_the_system_projects(array $abilities): void
    {
        $this->systemProject();
        $this->actingAsToken(self::OTHER_TOKEN_ID, $abilities);

        $this->getJson('/api/projects/all?include_system=1')
            ->assertStatus(403)
            ->assertJsonPath('code', ProjectListAllRequest::NEEDS_FULL_TOKEN)
            ->assertJsonPath('problems.0.field', 'include_system');
        $this->getJson('/api/projects/all')->assertStatus(200);
    }

    public function test_the_console_lists_system_projects_with_or_without_the_parameter(): void
    {
        $system = $this->systemProject();

        foreach (['/api/projects/all', '/api/projects/all?include_system=1'] as $uri) {
            $this->assertContains($system->username, array_column($this->getJson($uri)->assertStatus(200)->json('data'), 'username'), $uri);
        }
    }

    public function test_include_system_takes_only_a_boolean(): void
    {
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $this->getJson('/api/projects/all?include_system=maybe')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'include_system');
    }

    public function test_listing_system_projects_reaches_none_of_them(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $this->getJson("/api/projects/{$system->username}?include_system=1")->assertStatus(404);
        $this->deleteJson("/api/projects/{$system->username}?include_system=1")->assertStatus(404);

        Queue::assertNothingPushed();
    }

    public function test_the_mcp_summary_tool_does_not_list_a_system_project(): void
    {
        $system = $this->systemProject();
        $ordinary = $this->project();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $payload = json_decode((string) (new ProjectListSummaryTool())->handle(new McpRequest())->content(), true);

        $names = array_column($payload['projects'], 'name');
        $this->assertContains($ordinary->username, $names);
        $this->assertNotContains($system->username, $names);
    }

    public function test_another_token_finds_a_system_project_missing(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $missing = $this->getJson('/api/projects/no-such-project')->assertStatus(404)->getContent();

        $this->assertSame($missing, $this->getJson("/api/projects/{$system->username}")->assertStatus(404)->getContent());
    }

    /** Usernames are stored case-insensitively, so every spelling of the name reaches the same project. */
    public function test_another_token_finds_a_system_project_missing_in_any_letter_case(): void
    {
        $system = $this->systemProject();
        $system->email = null;
        $system->save();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $missing = $this->getJson('/api/projects/no-such-project')->assertStatus(404)->getContent();

        foreach ([strtoupper($system->username), ucfirst($system->username)] as $spelling) {
            $this->assertSame($missing, $this->getJson("/api/projects/{$spelling}")->assertStatus(404)->getContent());
            $this->getJson("/api/projects/{$spelling}/files/list?path=/")->assertStatus(404);
            $this->putJson("/api/projects/{$spelling}", ['email' => 'x@example.test'])->assertStatus(404);
        }

        $this->assertNull($system->refresh()->email);
    }

    public function test_another_token_cannot_delete_a_system_project(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $this->deleteJson("/api/projects/{$system->username}")->assertStatus(404);

        Queue::assertNothingPushed();
        $this->assertNotNull(User::findByUsername($system->username));
    }

    public function test_a_body_field_naming_a_system_project_finds_it_missing(): void
    {
        $system = $this->systemProject();
        $source = $this->project();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $missing = $this->postJson("/api/projects/{$source->username}/push", ['target' => 'no-such-project'])->getContent();

        $this->assertSame(
            $missing,
            $this->postJson("/api/projects/{$source->username}/push", ['target' => $system->username])->assertStatus(404)->getContent()
        );

        Queue::assertNothingPushed();
    }

    /** Copying a system project into an empty one would hand its files and databases to any token. */
    public function test_a_copy_from_a_system_project_finds_it_missing(): void
    {
        $system = $this->systemProject();
        $target = $this->project();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $copy = fn (string $from): array => ['source' => ['type' => 'project', 'from' => $from, 'copy_databases' => true]];

        $this->putJson("/api/projects/{$target->username}/source", $copy($system->username))
            ->assertStatus(404)
            ->assertExactJson(['message' => 'Project not found']);
        $this->postJson('/api/projects', ['name' => 'sp' . bin2hex(random_bytes(4))] + $copy($system->username))
            ->assertStatus(404)
            ->assertExactJson(['message' => 'Project not found']);

        Queue::assertNothingPushed();
    }

    public function test_a_domain_of_a_system_project_is_missing_to_another_token(): void
    {
        $system = $this->systemProject();
        $this->makeMainDomain($system, 'panel.example.test');
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $missing = $this->getJson('/api/domains/no-such.example.test')->assertStatus(404)->getContent();

        $this->assertSame($missing, $this->getJson('/api/domains/panel.example.test')->assertStatus(404)->getContent());
    }

    public function test_a_task_of_a_system_project_is_missing_and_unlisted_to_another_token(): void
    {
        $system = $this->systemProject();
        $task = Task::start(jobType: 'test', queue: 'default', username: $system->username);
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $missing = $this->getJson('/api/tasks/99999999')->assertStatus(404)->getContent();

        $this->assertSame($missing, $this->getJson("/api/tasks/{$task->id}")->assertStatus(404)->getContent());
        $this->assertNotContains(
            $task->id,
            array_column($this->getJson('/api/tasks?scope=all')->assertStatus(200)->json('data'), 'id')
        );
        $this->assertSame([], $this->getJson("/api/tasks?scope=all&username={$system->username}")->assertStatus(200)->json('data'));
    }

    public function test_another_token_cannot_change_the_api_access_of_a_system_project(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OTHER_TOKEN_ID);

        $this->deleteJson("/api/system/api-access/{$system->username}")->assertStatus(404);
        $this->assertNotContains(
            $system->username,
            array_column($this->getJson('/api/system/api-access')->assertStatus(200)->json('data'), 'project')
        );
    }

    public function test_its_own_token_reaches_it_and_reads_it_as_system(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OWN_TOKEN_ID);

        $this->getJson("/api/projects/{$system->username}")
            ->assertStatus(200)
            ->assertJsonPath('data.system', true)
            ->assertJsonPath('data.protected', true);
    }

    public function test_its_own_token_is_still_refused_a_delete(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OWN_TOKEN_ID);

        $message = $this->deleteJson("/api/projects/{$system->username}")
            ->assertStatus(409)
            ->assertJsonPath('code', EnsureProjectNotProtected::CODE)
            ->json('message');

        $this->assertStringContainsString('make it an ordinary project first', $message);

        $this->assertNotNull(User::findByUsername($system->username));
    }

    public function test_the_calling_token_names_the_project_its_api_access_belongs_to(): void
    {
        $system = $this->systemProject();

        $this->actingAsToken(self::OWN_TOKEN_ID);
        $this->getJson('/api/tokens/current')
            ->assertStatus(200)
            ->assertJsonPath('data.token_id', self::OWN_TOKEN_ID)
            ->assertJsonPath('data.project', $system->username)
            ->assertJsonPath('data.system', true);

        $this->actingAsToken(self::OTHER_TOKEN_ID);
        $this->getJson('/api/tokens/current')
            ->assertStatus(200)
            ->assertJsonPath('data.project', null)
            ->assertJsonPath('data.system', false);
    }

    public function test_the_setting_is_read_only_over_the_api(): void
    {
        $system = $this->systemProject();
        $this->actingAsToken(self::OWN_TOKEN_ID);

        $this->deleteJson("/api/projects/{$system->username}/settings/system")->assertStatus(403);

        $this->assertTrue($system->refresh()->isSystem());
    }

    public function test_the_console_sets_and_clears_the_setting(): void
    {
        $user = $this->project();

        $this->artisan('project:settings:set', [
            'key' => 'system',
            'value' => 'on',
            '--project' => $user->username,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue($user->refresh()->isSystem());
        $this->assertTrue($user->isProtected());

        $this->artisan('project:settings:unset', [
            'key' => 'system',
            '--project' => $user->username,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse($user->refresh()->isSystem());
        $this->assertFalse($user->isProtected());
    }

    public function test_protection_cannot_be_unset_while_the_project_is_system(): void
    {
        $system = $this->systemProject();

        $this->artisan('project:settings:unset', [
            'key' => 'protected',
            '--project' => $system->username,
            '--force' => true,
        ])->assertExitCode(1);

        $this->assertTrue($system->refresh()->isProtected());
    }

    private function systemProject(): User
    {
        $user = $this->project();
        $user->setDetails([User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $user->save();
        Setting::set(ApiAccess::SETTING, json_encode([
            ['project' => $user->username, 'scope' => ApiAccess::SCOPE_ALL, 'mcp' => false, 'token_id' => self::OWN_TOKEN_ID],
        ]));

        return $user;
    }

    private function project(): User
    {
        return $this->makeUser('sp' . bin2hex(random_bytes(4)), ['template' => 'dind']);
    }

    /**
     * @param  list<string>|null  $abilities
     */
    private function actingAsToken(int $id, ?array $abilities = null): void
    {
        $token = new PersonalAccessToken();
        $token->forceFill([
            'id' => $id,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'api',
            'token' => hash('sha256', "system-project-{$id}"),
            'abilities' => $abilities ?? TokenAbilities::build(api: true, mcp: true),
        ]);

        $admin = new Admin(['name' => 'root']);
        $admin->id = 1;
        $admin->withAccessToken($token);

        Auth::guard('api')->setUser($admin);
        Auth::setUser($admin);
        request()->setUserResolver(fn () => $admin);
    }
}
