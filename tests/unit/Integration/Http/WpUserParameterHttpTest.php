<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The {user} of a WordPress user route is passed to WP-CLI as a positional
 * argument, so a login starting with '-' would be read as an option, `--exec`
 * included. Every such route refuses it with the create's 422, not a 404 that
 * reads like an unknown user, and before the project is even read.
 */
class WpUserParameterHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function routes(): array
    {
        $base = '/api/projects/wp867-missing/wp/users';

        return [
            'update' => ['PUT', "{$base}/%s", ['role' => 'editor']],
            'delete' => ['DELETE', "{$base}/%s", []],
            'password' => ['PUT', "{$base}/%s/password", ['password' => 'long-password']],
            'sso' => ['POST', "{$base}/%s/sso", []],
            'application passwords' => ['GET', "{$base}/%s/application-passwords", []],
            'application password create' => ['POST', "{$base}/%s/application-passwords", ['name' => 'ci']],
            'application password delete' => ['DELETE', "{$base}/%s/application-passwords/6d0c5d1e-5b4b-4f8a-9f3e-0e1f2a3b4c5d", []],
        ];
    }

    /** @param array<string, string> $body */
    #[DataProvider('routes')]
    public function test_a_user_starting_with_a_dash_is_the_creates_422(string $method, string $uri, array $body): void
    {
        foreach (['--exec=x', rawurlencode('--exec=x'), '-x'] as $user) {
            $response = $this->json($method, sprintf($uri, $user), $body);

            $response->assertStatus(422);
            $this->assertSame(['user'], array_column($response->json('problems') ?? [], 'field'), $user);
            $this->assertSame(
                ["The user must not start with '-': WP-CLI would read it as an option."],
                $response->json('errors.user'),
            );
        }
    }

    /** @param array<string, string> $body */
    #[DataProvider('routes')]
    public function test_a_login_an_id_or_an_email_passes_to_the_project_lookup(string $method, string $uri, array $body): void
    {
        foreach (['jdoe', '5', 'admin@example.test', 'j.doe-2'] as $user) {
            $this->json($method, sprintf($uri, rawurlencode($user)), $body)->assertStatus(404);
        }
    }

    public function test_a_user_outside_the_login_grammar_is_a_422_too(): void
    {
        $this->putJson('/api/projects/wp867-missing/wp/users/'.rawurlencode("jdoe\n"), ['role' => 'editor'])
            ->assertStatus(422)
            ->assertJsonPath('errors.user.0', 'The user format is invalid.');
    }

    /**
     * WP-CLI gets its arguments as C strings, so "administrator\u0000" would make an administrator. Create and update
     * refuse a role outside a role name's grammar before the project is read; a role name passes on to the project
     * lookup.
     */
    public function test_a_role_outside_a_role_names_grammar_is_a_422_on_create_and_update(): void
    {
        $create = ['login' => 'h', 'email' => 'h@example.test', 'password' => 'long-password'];
        foreach (["administrator\0", "administrator\n", '-x', '--exec=x', 'editor role'] as $role) {
            $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['role' => $role])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['role']);
            $this->putJson('/api/projects/wp867-missing/wp/users/jdoe', ['role' => $role])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['role']);
        }
        foreach (['administrator', 'shop_manager', 'wpseo-editor'] as $role) {
            $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['role' => $role])->assertStatus(404);
            $this->putJson('/api/projects/wp867-missing/wp/users/jdoe', ['role' => $role])->assertStatus(404);
        }
    }

    /**
     * The user write routes take their fields as sent, not through the global TrimStrings, so the role and login
     * grammars judge what WP-CLI would get; an empty role is still null (no role).
     */
    public function test_a_login_or_role_is_checked_as_sent_not_trimmed(): void
    {
        $create = ['email' => 'h@example.test', 'password' => 'long-password'];
        foreach (["admin\0", " admin", "admin\n"] as $login) {
            $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['login' => $login])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['login']);
        }
        $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['login' => 'admin', 'role' => ' editor'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role']);
        $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['login' => 'admin', 'role' => ''])->assertStatus(404);
        $this->putJson('/api/projects/wp867-missing/wp/users/jdoe', ['role' => ''])->assertStatus(404);
    }

    /** WordPress keeps a display name in a 250-character column and answered a longer one with "Unknown error". */
    public function test_a_display_name_over_250_characters_is_a_422_on_its_field_on_create_and_update(): void
    {
        $create = ['login' => 'h', 'email' => 'h@example.test', 'password' => 'long-password'];
        $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['display_name' => str_repeat('d', 10000)])
            ->assertStatus(422)
            ->assertJsonPath('errors.display_name.0', 'The display name must not be greater than 250 characters.');
        $this->putJson('/api/projects/wp867-missing/wp/users/jdoe', ['display_name' => str_repeat('ż', 251)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['display_name']);

        $this->postJson('/api/projects/wp867-missing/wp/users', $create + ['display_name' => str_repeat('ż', 250)])->assertStatus(404);
        $this->putJson('/api/projects/wp867-missing/wp/users/jdoe', ['display_name' => str_repeat('d', 250)])->assertStatus(404);
    }
}
