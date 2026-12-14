<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Lib\Project\ApiAccess;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\PanelEditionSwitch;
use App\System\PanelSelfProject;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * PUT and GET /system/panel-edition: who may switch the engine-hosted panel, to which images, and when.
 */
class SystemPanelEditionHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PANEL_TOKEN_ID = 955501;

    private const OPERATOR_TOKEN_ID = 955502;

    private const OTHER_PROJECT_TOKEN_ID = 955503;

    private const COMMUNITY = 'ghcr.io/panelalpha/single-server-community:v2.1.0';

    private FakeEditionSwitch $switch;

    private FakeSelfProject $panel;

    private bool $updating = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);

        $test = $this;
        $system = new class ($test) extends System {
            public function __construct(private readonly SystemPanelEditionHttpTest $test)
            {
            }

            public function isUpdateScriptRunning(): bool
            {
                return $this->test->updating();
            }
        };
        $this->app->instance(System::class, $system);
        $this->switch = new FakeEditionSwitch($system);
        $this->app->instance(PanelEditionSwitch::class, $this->switch);
        $this->panel = new FakeSelfProject($system);
        $this->panel->images = ['panel' => self::COMMUNITY];
        $this->app->instance(PanelSelfProject::class, $this->panel);

        $panel = $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->panel->system = [$panel->username];
        $other = $this->makeUser('shop', ['template' => 'dind']);
        Setting::set(ApiAccess::SETTING, json_encode([
            ['project' => $panel->username, 'scope' => ApiAccess::SCOPE_ALL, 'mcp' => false, 'token_id' => self::PANEL_TOKEN_ID],
            ['project' => $other->username, 'scope' => ApiAccess::SCOPE_SELF, 'mcp' => false, 'token_id' => self::OTHER_PROJECT_TOKEN_ID],
        ]));
    }

    public function updating(): bool
    {
        return $this->updating;
    }

    public function test_the_panels_own_token_switches_it_to_the_edition_of_the_same_tag(): void
    {
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(202)
            ->assertExactJson([
                'status' => 'queued',
                'edition' => 'single-server-pro',
                'image' => 'ghcr.io/panelalpha/single-server-pro:v2.1.0',
                'previous_image' => self::COMMUNITY,
                'run_id' => '20261214-153012-a1b2c3',
            ]);

        $this->assertSame([['panel', 'single-server-pro', 'v2.1.0', self::COMMUNITY]], $this->switch->started);
    }

    public function test_a_full_access_token_switches_the_one_panel_there_is(): void
    {
        $this->actingAsToken(self::OPERATOR_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-business'])->assertStatus(202);
        $this->getJson('/api/system/panel-edition')->assertOk()->assertJsonPath('status', 'idle');
        $this->assertSame([['panel', 'single-server-business', 'v2.1.0', self::COMMUNITY]], $this->switch->started);
    }

    public function test_the_console_switches_the_panel(): void
    {
        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])->assertStatus(202);
        $this->assertSame(['panel'], array_column($this->switch->started, 0));
    }

    /** @return array<string, array{list<string>}> */
    public static function limitedAbilities(): array
    {
        return [
            'limited to the route' => [TokenAbilities::build(api: true, mcp: true, routes: ['PUT /system/panel-edition', 'GET /system/panel-edition'])],
            'limited to a project' => [TokenAbilities::build(api: true, mcp: true, projects: ['shop'])],
        ];
    }

    /** @param list<string> $abilities */
    #[DataProvider('limitedAbilities')]
    public function test_a_limited_token_is_refused(array $abilities): void
    {
        $this->actingAsToken(self::OPERATOR_TOKEN_ID, $abilities);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])->assertStatus(403);
        $this->getJson('/api/system/panel-edition')->assertStatus(403);
        $this->assertSame([], $this->switch->started);
    }

    public function test_another_projects_token_is_refused(): void
    {
        $this->actingAsToken(self::OTHER_PROJECT_TOKEN_ID, TokenAbilities::build(api: true, mcp: false, projects: ['shop']));

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])->assertStatus(403);
        $this->assertSame([], $this->switch->started);
    }

    public function test_a_route_limited_token_is_refused_with_its_own_code(): void
    {
        $this->actingAsToken(self::OPERATOR_TOKEN_ID, TokenAbilities::build(api: true, mcp: false, routes: ['PUT /system/panel-edition']));

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'panel_edition_forbidden');
    }

    /** @return array<string, array{mixed}> */
    public static function notAnEdition(): array
    {
        return [
            'multi server' => ['multi-server-business'],
            'an image' => ['ghcr.io/acme/evil:latest'],
            'a path' => ['../single-server-pro'],
            'empty' => [''],
            'a list' => [['single-server-pro']],
        ];
    }

    #[DataProvider('notAnEdition')]
    public function test_only_a_single_server_edition_is_taken(mixed $edition): void
    {
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => $edition])
            ->assertStatus(422)
            ->assertJsonValidationErrors('edition');
        $this->putJson('/api/system/panel-edition', [])->assertStatus(422)->assertJsonValidationErrors('edition');
        $this->assertSame([], $this->switch->started);
    }

    public function test_an_image_or_a_tag_in_the_body_is_never_used(): void
    {
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', [
            'edition' => 'single-server-pro', 'image' => 'ghcr.io/acme/evil', 'image_tag' => 'latest',
        ])->assertStatus(202)->assertJsonPath('image', 'ghcr.io/panelalpha/single-server-pro:v2.1.0');
    }

    public function test_the_same_edition_is_a_conflict(): void
    {
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-community'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_on_edition');

        $this->panel->images = ['panel' => 'ghcr.io/panelalpha/panel:v2.1.0'];
        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-community'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_on_edition');
        $this->assertSame([], $this->switch->started);
    }

    public function test_the_community_release_image_switches_with_its_tag(): void
    {
        $this->panel->images = ['panel' => 'ghcr.io/panelalpha/panel:v2.1.0'];
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(202)
            ->assertJsonPath('image', 'ghcr.io/panelalpha/single-server-pro:v2.1.0')
            ->assertJsonPath('previous_image', 'ghcr.io/panelalpha/panel:v2.1.0');
    }

    public function test_no_panel_is_a_conflict(): void
    {
        $this->panel->images = [];
        $this->actingAsToken(self::OPERATOR_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'panel_not_found');
    }

    public function test_two_panels_to_choose_from_is_a_conflict_for_an_operator_but_not_for_a_panels_own_token(): void
    {
        $this->makeUser('panel2', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->panel->system = ['panel', 'panel2'];
        $this->panel->images = ['panel' => self::COMMUNITY, 'panel2' => self::COMMUNITY];

        $this->actingAsToken(self::OPERATOR_TOKEN_ID);
        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'panel_not_found');

        $this->actingAsToken(self::PANEL_TOKEN_ID);
        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])->assertStatus(202);
        $this->assertSame(['panel'], array_column($this->switch->started, 0));
    }

    /** @return array<string, array{string, string}> */
    public static function unswitchable(): array
    {
        return [
            'by digest' => ['ghcr.io/panelalpha/single-server-community@sha256:' . str_repeat('a', 64), 'panel_image_unknown'],
            'multi server' => ['ghcr.io/panelalpha/multi-server-business:v2.1.0', 'edition_change_unsupported'],
            'no edition' => ['ghcr.io/acme/panel:1.0', 'panel_not_found'],
        ];
    }

    #[DataProvider('unswitchable')]
    public function test_a_panel_image_without_an_edition_and_a_tag_is_not_switched(string $image, string $code): void
    {
        $this->panel->images = ['panel' => $image];
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(409)
            ->assertJsonPath('code', $code);
        $this->assertSame([], $this->switch->started);
    }

    public function test_a_running_engine_update_is_a_conflict(): void
    {
        $this->updating = true;
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'engine_update_running');
        $this->assertSame([], $this->switch->started);
    }

    public function test_a_running_switch_is_a_conflict(): void
    {
        $this->switch->record['status'] = 'running';
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->putJson('/api/system/panel-edition', ['edition' => 'single-server-pro'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'panel_edition_switch_running');
        $this->assertSame([], $this->switch->started);
    }

    public function test_an_engine_update_waits_for_a_running_switch(): void
    {
        $this->switch->record['status'] = 'queued';

        $this->putJson('/api/system/update')
            ->assertStatus(409)
            ->assertJsonPath('code', 'panel_edition_switch_running');
    }

    public function test_the_status_is_the_run_record(): void
    {
        $this->switch->record = [
            'status' => 'rolled_back',
            'edition' => 'single-server-pro',
            'image' => 'ghcr.io/panelalpha/single-server-pro:v2.1.0',
            'previous_image' => self::COMMUNITY,
            'run_id' => '20261214-153012-a1b2c3',
            'started_at' => 1797262212,
            'finished_at' => 1797262390,
            'reason' => 'the panel at https://panel.test answers HTTP 500, not 200',
        ];
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->getJson('/api/system/panel-edition')->assertOk()->assertExactJson($this->switch->record);
    }

    public function test_the_system_project_stays_protected_from_its_own_token_elsewhere(): void
    {
        $this->actingAsToken(self::PANEL_TOKEN_ID);

        $this->postJson('/api/projects/panel/deploy-archive', [])
            ->assertStatus(409)
            ->assertJsonPath('code', 'project_protected');
    }

    /** @param list<string>|null $abilities */
    private function actingAsToken(int $id, ?array $abilities = null): void
    {
        $token = new PersonalAccessToken();
        $token->forceFill([
            'id' => $id,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'api',
            'token' => hash('sha256', "panel-edition-{$id}"),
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

/** @internal */
final class FakeEditionSwitch extends PanelEditionSwitch
{
    /** @var list<list<string>> */
    public array $started = [];

    /** @var array<string, mixed> */
    public array $record = [
        'status' => 'idle', 'edition' => null, 'image' => null, 'previous_image' => null, 'run_id' => null,
        'started_at' => null, 'finished_at' => null, 'reason' => null,
    ];

    public function status(): array
    {
        /** @phpstan-ignore return.type */
        return $this->record;
    }

    public function start(string $project, string $edition, string $imageTag, string $previousImage): array
    {
        $this->started[] = [$project, $edition, $imageTag, $previousImage];

        return [
            'status' => 'queued',
            'edition' => $edition,
            'image' => "ghcr.io/panelalpha/{$edition}:{$imageTag}",
            'previous_image' => $previousImage,
            'run_id' => '20261214-153012-a1b2c3',
        ];
    }
}

/** @internal */
final class FakeSelfProject extends PanelSelfProject
{
    /** @var array<string, string> */
    public array $images = [];

    /** @var list<string> */
    public array $system = [];

    protected function systemProjects(): array
    {
        return $this->system;
    }

    protected function compose(string $username): ?string
    {
        $image = $this->images[$username] ?? null;

        return $image === null ? null : "services:\n  panel:\n    image: {$image}\n";
    }
}
