<?php

namespace Tests\Unit\Backup\Template;

use App\Lib\Backup\Template\AdminClaim;
use App\Lib\Backup\Template\WordPressAdmin;
use PHPUnit\Framework\TestCase;

/** The owner's rule for the administrator of a WordPress made from a template: e-mail first, then login, then a new user. */
class AdminClaimTest extends TestCase
{
    private WordPressAdmin $admin;

    protected function setUp(): void
    {
        $this->admin = new WordPressAdmin('owner', 'owner@example.test', 'a long secret');
    }

    public function test_a_user_with_the_email_gets_the_password_and_the_role_and_keeps_its_login(): void
    {
        $claim = AdminClaim::decide(['ID' => '7', 'user_login' => 'editor'], ['ID' => '1', 'user_login' => 'owner'], $this->admin);

        $this->assertSame(AdminClaim::BY_EMAIL, $claim->rule);
        $this->assertSame('7', $claim->id);
        $this->assertSame('editor', $claim->login);
        $this->assertSame(['password' => 'a long secret', 'role' => 'administrator'], $claim->update($this->admin));
    }

    public function test_without_one_a_user_with_the_login_also_gets_the_email(): void
    {
        $claim = AdminClaim::decide(null, ['ID' => '1', 'user_login' => 'Owner'], $this->admin);

        $this->assertSame(AdminClaim::BY_LOGIN, $claim->rule);
        $this->assertSame('1', $claim->id);
        $this->assertSame('Owner', $claim->login);
        $this->assertSame(['email' => 'owner@example.test', 'password' => 'a long secret', 'role' => 'administrator'], $claim->update($this->admin));
    }

    public function test_without_either_a_new_administrator_is_made_under_the_login(): void
    {
        $claim = AdminClaim::decide(null, null, $this->admin);

        $this->assertSame(AdminClaim::NEW_USER, $claim->rule);
        $this->assertNull($claim->id);
        $this->assertSame('owner', $claim->login);
    }
}
