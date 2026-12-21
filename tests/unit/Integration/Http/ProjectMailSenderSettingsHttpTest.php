<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Http\Controllers\User\ProjectSettingController;
use App\Http\Middleware\Authenticate;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\System\Project\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The sender rule keeps one project from mailing as another, so a token limited to projects cannot widen it. */
class ProjectMailSenderSettingsHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    public function test_a_project_token_may_not_change_the_mail_sender_settings(): void
    {
        $user = $this->makeUser('ms' . bin2hex(random_bytes(4)), ['template' => 'dind']);
        $this->actingAsToken([$user->username]);

        foreach (Settings::MAIL_KEYS as $key) {
            $this->putJson("/api/projects/{$user->username}/settings/{$key}", ['value' => $key === Settings::KEY_MAIL_ANY_SENDER ? 'on' : 'brand.example'])
                ->assertStatus(403)
                ->assertJsonPath('code', ProjectSettingController::OPERATOR_ONLY);
            $this->deleteJson("/api/projects/{$user->username}/settings/{$key}")
                ->assertStatus(403)
                ->assertJsonPath('code', ProjectSettingController::OPERATOR_ONLY);
        }

        $user->refresh();
        $this->assertSame([], Settings::mailSenderDomainsExtraOf($user));
        $this->assertFalse(Settings::mailAnySenderOf($user));
    }

    public function test_a_project_token_may_not_change_the_workload(): void
    {
        $user = $this->makeUser('ms' . bin2hex(random_bytes(4)), ['template' => 'dind']);
        $this->actingAsToken([$user->username]);

        $this->putJson("/api/projects/{$user->username}/settings/" . Settings::KEY_WORKLOAD, ['value' => 'worker'])
            ->assertStatus(403)
            ->assertJsonPath('code', ProjectSettingController::OPERATOR_ONLY);

        $this->assertNull($user->refresh()->getWorkloadSetting());
    }

    public function test_a_project_token_reads_them_back(): void
    {
        $user = $this->makeUser('ms' . bin2hex(random_bytes(4)), [
            'template' => 'dind',
            Settings::DETAIL_MAIL_SENDER_DOMAINS_EXTRA => ['brand.example', 'shop.example.org'],
            Settings::DETAIL_MAIL_ANY_SENDER => true,
        ]);
        $this->actingAsToken([$user->username]);

        $this->getJson("/api/projects/{$user->username}/settings/" . Settings::KEY_MAIL_SENDER_DOMAINS_EXTRA)
            ->assertStatus(200)
            ->assertJsonPath('data.value', 'brand.example,shop.example.org');
        $this->getJson("/api/projects/{$user->username}/settings/" . Settings::KEY_MAIL_ANY_SENDER)
            ->assertStatus(200)
            ->assertJsonPath('data.value', 'on');
    }

    /** @param list<string> $projects */
    private function actingAsToken(array $projects): void
    {
        $token = new PersonalAccessToken();
        $token->forceFill([
            'id' => 933312,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'api',
            'token' => hash('sha256', 'mail-sender-api'),
            'abilities' => TokenAbilities::build(api: true, mcp: true, projects: $projects),
        ]);

        $admin = new Admin(['name' => 'root']);
        $admin->id = 1;
        $admin->withAccessToken($token);

        Auth::guard('api')->setUser($admin);
        Auth::setUser($admin);
        request()->setUserResolver(fn () => $admin);
    }
}
