<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System\Project\PhpHosting\WordPress\Users;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Only the listed fields are taken, over REST and the `wp_user_list` MCP tool: WP-CLI reads a field it does not know as
 * user meta, so any name such as `user_pass` could reach a secret. Anything else is a 422 before the project is read.
 */
class WpUserListFieldsHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const USERS = '/api/projects/wp1520-missing/wp/users';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_a_field_outside_the_list_is_a_422_on_fields(): void
    {
        foreach (['user_pass', 'user_login,user_pass,user_email', 'user_activation_key', 'all', 'session_tokens', 'USER_PASS', 'pass', '_two_factor_totp_key'] as $fields) {
            $this->getJson(self::USERS.'?fields='.$fields)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['fields']);
        }
    }

    public function test_the_listed_fields_pass_to_the_project_lookup(): void
    {
        foreach (['ID,user_login,display_name,user_email,user_registered,roles', 'id,user_login', 'user_url,user_nicename'] as $fields) {
            $this->getJson(self::USERS.'?fields='.$fields)->assertStatus(404);
        }
        $this->getJson(self::USERS)->assertStatus(404);
    }

    public function test_the_wordpress_module_refuses_the_same_fields(): void
    {
        $this->assertSame(['user_pass'], Users::refusedListFields('ID,user_login,user_pass'));
        $this->assertSame([], Users::refusedListFields(implode(',', Users::LIST_FIELDS)));
    }
}
