<?php

namespace Tests\Integration\Overlay;

use App\Http\Middleware\Authenticate;
use App\Lib\Overlay\Overlay;
use App\Lib\Overlay\OverlayService;
use App\Mcp\Tools\Api\Projects\ProjectOverlaySetTool;
use App\Models\User;
use Laravel\Mcp\Request as McpRequest;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** GET, PUT and DELETE on the global and the per-project overlay: what each asks the overlay service to do, and the state it answers with. */
class OverlayHttpTest extends TestCase
{
    use InMemoryDatabase;

    private OverlayService $overlays;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeUser('shop');
        $this->overlays = new class extends OverlayService
        {
            /** @var list<string> */
            public array $calls = [];

            private ?Overlay $global = null;

            /** @var array<string, array{0: ?Overlay, 1: bool}> */
            private array $projects = [];

            public function __construct() {}

            public function setGlobal(Overlay $overlay): void
            {
                $this->calls[] = 'set global';
                $this->global = $overlay;
            }

            public function removeGlobal(): void
            {
                $this->calls[] = 'remove global';
                $this->global = null;
            }

            public function setProject(User $user, ?Overlay $overlay, bool $showGlobal): void
            {
                $this->calls[] = "set {$user->username}";
                $this->projects[$user->username] = [$overlay, $showGlobal];
            }

            public function removeProject(User $user): void
            {
                $this->calls[] = "remove {$user->username}";
                unset($this->projects[$user->username]);
            }

            public function projectState(User $user): array
            {
                [$own, $showGlobal] = $this->projects[$user->username] ?? [null, true];

                return [
                    'html' => $own?->html,
                    'position' => $own?->position->value,
                    'show_global' => $showGlobal,
                    'global' => $this->global?->toArray(),
                    'active' => $own !== null || ($showGlobal && $this->global !== null),
                ];
            }

            public function global(): ?Overlay
            {
                return $this->global;
            }
        };
        $this->app->instance(OverlayService::class, $this->overlays);
    }

    public function test_the_global_overlay_is_set_shown_and_removed(): void
    {
        $this->getJson('/api/system/overlay')->assertOk()->assertExactJson(['overlay' => null]);

        $this->putJson('/api/system/overlay', ['html' => '<p>Maintenance tonight</p>', 'position' => 'head_end'])
            ->assertOk()
            ->assertExactJson(['overlay' => ['html' => '<p>Maintenance tonight</p>', 'position' => 'head_end']]);
        $this->getJson('/api/system/overlay')->assertOk()->assertJsonPath('overlay.html', '<p>Maintenance tonight</p>');

        $this->deleteJson('/api/system/overlay')->assertOk()->assertExactJson(['overlay' => null]);
        $this->assertSame(['set global', 'remove global'], $this->overlays->calls);
    }

    public function test_a_global_overlay_without_html_is_refused(): void
    {
        $this->putJson('/api/system/overlay', ['html' => ''])->assertUnprocessable()->assertJsonValidationErrors('html');

        $this->assertSame([], $this->overlays->calls);
    }

    public function test_a_project_overlay_is_set_shown_and_removed(): void
    {
        $this->getJson('/api/projects/shop/overlay')->assertOk()->assertJsonPath('active', false);

        $this->putJson('/api/projects/shop/overlay', ['html' => '<b>Staging</b>', 'show_global' => false])
            ->assertOk()
            ->assertJsonPath('html', '<b>Staging</b>')
            ->assertJsonPath('position', 'body_end')
            ->assertJsonPath('show_global', false)
            ->assertJsonPath('active', true);

        $this->deleteJson('/api/projects/shop/overlay')->assertOk()->assertJsonPath('html', null)->assertJsonPath('show_global', true);
        $this->assertSame(['set shop', 'remove shop'], $this->overlays->calls);
    }

    public function test_an_unknown_field_is_refused_and_the_overlay_kept(): void
    {
        $this->putJson('/api/projects/shop/overlay', ['html' => '<b>Staging</b>'])->assertOk();

        $this->putJson('/api/projects/shop/overlay', ['overley' => '<div>typo</div>'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'overley')
            ->assertJsonPath('problems.0.code', 'unknown_field');
        $this->putJson('/api/system/overlay', ['html' => '<p>x</p>', 'positon' => 'head_end'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'positon')
            ->assertJsonPath('problems.0.code', 'unknown_field');

        $this->getJson('/api/projects/shop/overlay')->assertOk()->assertJsonPath('html', '<b>Staging</b>');
        $this->assertSame(['set shop'], $this->overlays->calls);
    }

    public function test_an_unknown_project_has_no_overlay(): void
    {
        $this->getJson('/api/projects/nobody/overlay')->assertNotFound();
        $this->putJson('/api/projects/nobody/overlay', ['html' => '<b>x</b>'])->assertNotFound();
        $this->deleteJson('/api/projects/nobody/overlay')->assertNotFound();

        $this->assertSame([], $this->overlays->calls);
    }

    /** 5000 emoji are 5000 characters but 20000 bytes: the character cap let them through and the overlay threw a 500. */
    public function test_a_project_overlay_over_the_byte_cap_is_a_422_naming_html(): void
    {
        $this->putJson('/api/projects/shop/overlay', ['html' => str_repeat("\u{1F600}", 5000)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('html');
        $this->putJson('/api/projects/shop/overlay', ['html' => str_repeat("\u{4E2D}", 7000)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('html');

        $this->assertSame([], $this->overlays->calls);
    }

    public function test_the_global_overlay_over_the_byte_cap_is_a_422_naming_html(): void
    {
        $this->putJson('/api/system/overlay', ['html' => str_repeat("\u{1F600}", 5000)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('html');

        $this->assertSame([], $this->overlays->calls);
    }

    public function test_a_multibyte_overlay_of_exactly_the_byte_cap_is_set(): void
    {
        $html = str_repeat("\u{1F600}", Overlay::MAX_HTML_BYTES / 4);

        $this->putJson('/api/projects/shop/overlay', ['html' => $html])->assertOk()->assertJsonPath('html', $html);
        $this->putJson('/api/system/overlay', ['html' => $html])->assertOk();

        $this->assertSame(['set shop', 'set global'], $this->overlays->calls);
    }

    public function test_the_mcp_tool_answers_the_same_422(): void
    {
        $response = app(ProjectOverlaySetTool::class)->handle(new McpRequest(['name' => 'shop', 'html' => str_repeat("\u{1F600}", 5000)]));

        $payload = json_decode((string) $response->content(), true);
        $this->assertSame(422, $payload['status'] ?? null, (string) $response->content());
        $this->assertSame([], $this->overlays->calls);
    }
}
