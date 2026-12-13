<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System\Project\SitePasswordProtection;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\File;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A site password with a username: set over the API, shown without the password, and asked for by Basic auth and the
 * password form. Without one any username passes, as before.
 */
class SitePasswordUsernameHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->tmpRoot = sys_get_temp_dir().'/site-password-user-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot, 0755, true);
        $client = $this->tmpRoot.'/pa-root';
        $labels = json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']);
        file_put_contents($client, "#!/bin/sh\ncase \"\$*\" in *compose.serviceContainers*) echo ".escapeshellarg((string) $labels)." ;; esac\nexit 0\n");
        chmod($client, 0755);
        LocalRoot::answerWith($client);

        $this->shop = $this->makeUser('shop');
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        File::deleteDirectory($this->tmpRoot);
        parent::tearDown();
    }

    public function test_a_username_is_stored_and_shown_without_the_password(): void
    {
        $this->putJson('/api/projects/shop/password', ['password' => 'open-sesame', 'site_username' => 'client'])
            ->assertOk()
            ->assertJsonPath('data.details.password_protection', true)
            ->assertJsonPath('data.details.password_protection_username', 'client')
            ->assertJsonMissingPath('data.details.'.SitePasswordProtection::DETAIL_USERNAME)
            ->assertJsonMissingPath('data.details.site_password_hash');

        $this->assertSame('client', SitePasswordProtection::username($this->shop->refresh()));
    }

    /**
     * bcrypt reads only the first 72 bytes, so any 72-byte prefix of a longer password would open the site.
     */
    public function test_a_password_longer_than_bcrypt_reads_is_refused_and_one_at_the_limit_is_set(): void
    {
        foreach ([str_repeat('A', 73), str_repeat('A', 200), str_repeat("\u{1F512}", 19)] as $password) {
            $this->putJson('/api/projects/shop/password', ['password' => $password])
                ->assertUnprocessable()
                ->assertJsonPath('errors.password.0', SitePasswordProtection::PASSWORD_TOO_LONG);
        }
        $this->assertFalse(SitePasswordProtection::isEnabled($this->shop->refresh()));

        $this->putJson('/api/projects/shop/password', ['password' => str_repeat('A', 72)])
            ->assertOk()
            ->assertJsonPath('data.details.password_protection', true);
    }

    public function test_set_itself_refuses_a_password_longer_than_bcrypt_reads(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(SitePasswordProtection::PASSWORD_TOO_LONG);

        SitePasswordProtection::set($this->shop, str_repeat('A', 73));
    }

    public function test_setting_the_password_again_without_a_username_forgets_it(): void
    {
        SitePasswordProtection::set($this->shop, 'first', 'client');

        $this->putJson('/api/projects/shop/password', ['password' => 'second'])
            ->assertOk()
            ->assertJsonPath('data.details.password_protection_username', null);

        $this->assertNull(SitePasswordProtection::username($this->shop->refresh()));
    }

    public function test_removing_the_password_removes_the_username(): void
    {
        SitePasswordProtection::set($this->shop, 'pw', 'client');

        $this->deleteJson('/api/projects/shop/password')
            ->assertOk()
            ->assertJsonPath('data.details.password_protection', false)
            ->assertJsonPath('data.details.password_protection_username', null);

        $this->assertArrayNotHasKey(SitePasswordProtection::DETAIL_USERNAME, $this->shop->refresh()->getDetails());
    }

    public function test_a_username_basic_auth_cannot_carry_is_refused(): void
    {
        foreach (['a:b', "line\nbreak", str_repeat('u', 65)] as $username) {
            $this->putJson('/api/projects/shop/password', ['password' => 'pw', 'site_username' => $username])
                ->assertStatus(422)
                ->assertJsonValidationErrors('site_username');
        }

        $this->assertFalse(SitePasswordProtection::isEnabled($this->shop->refresh()));
    }

    /** Trimmed first, a blank one became no username and any username passed; one with spaces around it became another. */
    public function test_a_blank_or_padded_username_is_refused_rather_than_dropped(): void
    {
        foreach (['   ', "\0", "\t", ' client', 'client '] as $username) {
            $this->putJson('/api/projects/shop/password', ['password' => 'pw', 'site_username' => $username])
                ->assertStatus(422)
                ->assertJsonValidationErrors('site_username');
        }

        $this->assertFalse(SitePasswordProtection::isEnabled($this->shop->refresh()));
    }

    /** bcrypt cannot hash a NUL byte: it was a 500. */
    public function test_a_nul_byte_in_the_password_is_refused_with_a_422(): void
    {
        $this->putJson('/api/projects/shop/password', ['password' => "open\0sesame"])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertFalse(SitePasswordProtection::isEnabled($this->shop->refresh()));
    }

    public function test_basic_auth_needs_the_username_when_there_is_one(): void
    {
        SitePasswordProtection::set($this->shop, 'open-sesame', 'client');
        $basic = static fn (string $pair): array => ['Authorization' => 'Basic '.base64_encode($pair)];

        $this->get('/api/internal/site-password/shop/check', $basic('client:open-sesame'))->assertOk();
        $this->get('/api/internal/site-password/shop/check', $basic('Client:open-sesame'))->assertUnauthorized();
        $this->get('/api/internal/site-password/shop/check', $basic(':open-sesame'))->assertUnauthorized();
        $this->get('/api/internal/site-password/shop/check', $basic('client:wrong'))->assertUnauthorized();
    }

    public function test_without_a_username_any_username_passes(): void
    {
        SitePasswordProtection::set($this->shop, 'open-sesame');

        $this->get('/api/internal/site-password/shop/check', ['Authorization' => 'Basic '.base64_encode('anyone:open-sesame')])->assertOk();
        $this->assertStringNotContainsString('name="username"', (string) $this->get('/api/internal/site-password/shop/gate')->getContent());
    }

    public function test_the_password_form_asks_for_the_username_and_checks_it(): void
    {
        SitePasswordProtection::set($this->shop, 'open-sesame', 'client');

        $this->assertStringContainsString('name="username"', (string) $this->get('/api/internal/site-password/shop/gate')->getContent());

        $wrong = $this->post('/api/internal/site-password/shop/login', ['username' => 'other', 'password' => 'open-sesame', 'redirect' => '/']);
        $wrong->assertUnauthorized();
        $this->assertStringContainsString('Incorrect username or password.', (string) $wrong->getContent());

        $this->post('/api/internal/site-password/shop/login', ['username' => 'client', 'password' => 'open-sesame', 'redirect' => '/cart'])
            ->assertRedirect('/cart')
            ->assertCookie(SitePasswordProtection::COOKIE_NAME);
    }
}
