<?php

namespace Tests\Integration\System\Project;

use App\System\Project\SitePasswordProtection;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The site-password cookie is signed with the project row's own identity, so a cookie captured from a deleted
 * project cannot open a later project created under the same username.
 */
class SitePasswordCookieReuseTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    public function test_a_cookie_from_a_deleted_project_does_not_open_a_new_project_with_the_same_name(): void
    {
        $details = [
            SitePasswordProtection::DETAIL_ENABLED => true,
            SitePasswordProtection::DETAIL_HASH => password_hash('open-sesame', PASSWORD_BCRYPT),
            SitePasswordProtection::DETAIL_VERSION => 1,
        ];

        $first = $this->makeUser('shop', $details);
        $firstId = $first->id;
        $cookie = SitePasswordProtection::cookieValue($first);
        $this->assertTrue(SitePasswordProtection::cookieIsValid($first, $cookie));

        $first->delete();
        $second = $this->makeUser('shop', $details);

        $this->assertNotSame($firstId, $second->id);
        $this->assertTrue(SitePasswordProtection::isEnabled($second));
        $this->assertFalse(SitePasswordProtection::cookieIsValid($second, $cookie));
        $this->assertTrue(SitePasswordProtection::cookieIsValid($second, SitePasswordProtection::cookieValue($second)));
    }

    public function test_a_cookie_in_the_old_username_version_format_is_rejected(): void
    {
        $user = $this->makeUser('shop', [
            SitePasswordProtection::DETAIL_ENABLED => true,
            SitePasswordProtection::DETAIL_HASH => password_hash('open-sesame', PASSWORD_BCRYPT),
            SitePasswordProtection::DETAIL_VERSION => 1,
        ]);
        $legacy = '1.'.hash_hmac('sha256', 'shop|1', str_repeat('k', 32));

        $this->assertFalse(SitePasswordProtection::cookieIsValid($user, $legacy));
        $this->assertTrue(SitePasswordProtection::cookieIsValid($user, SitePasswordProtection::cookieValue($user)));
    }
}
