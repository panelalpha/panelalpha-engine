<?php

namespace Tests\Unit\System;

use App\System\Services\PureFtpd;
use PHPUnit\Framework\TestCase;

/** A suspended project's FTP logins are turned off in pure-pw's passwd file, and only its own; unsuspend restores them. */
class PureFtpdSuspendedLoginsTest extends TestCase
{
    private const PASSWD = "shop_ftp:\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n"
        ."shop_logs:\$2y\$10\$logshash:1001:1001::/home/shop/./logs/./::::::::::::\n"
        ."blog_ftp:\$2y\$10\$bloghash:1002:1002::/home/blog/./::::::::::::\n";

    public function test_suspending_marks_every_login_of_the_uid_and_no_other(): void
    {
        $off = PureFtpd::withLoginsEnabled(self::PASSWD, 1001, false);

        $this->assertSame(
            "shop_ftp:!\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n"
            ."shop_logs:!\$2y\$10\$logshash:1001:1001::/home/shop/./logs/./::::::::::::\n"
            ."blog_ftp:\$2y\$10\$bloghash:1002:1002::/home/blog/./::::::::::::\n",
            $off,
        );
    }

    public function test_unsuspending_gives_back_the_same_file(): void
    {
        $off = PureFtpd::withLoginsEnabled(self::PASSWD, 1001, false);

        $this->assertSame(self::PASSWD, PureFtpd::withLoginsEnabled($off, 1001, true));
    }

    public function test_applying_the_same_state_twice_changes_nothing(): void
    {
        $off = PureFtpd::withLoginsEnabled(self::PASSWD, 1001, false);

        $this->assertSame($off, PureFtpd::withLoginsEnabled($off, 1001, false));
        $this->assertSame(self::PASSWD, PureFtpd::withLoginsEnabled(self::PASSWD, 1001, true));
    }

    public function test_a_uid_that_is_only_a_prefix_of_another_is_not_touched(): void
    {
        $this->assertSame(self::PASSWD, PureFtpd::withLoginsEnabled(self::PASSWD, 100, false));
    }

    public function test_the_logins_to_turn_are_the_uid_s_own_not_yet_in_the_state_asked_for(): void
    {
        $this->assertSame(['shop_ftp', 'shop_logs'], PureFtpd::loginsToTurn(self::PASSWD, 1001, false));
        $this->assertSame([], PureFtpd::loginsToTurn(self::PASSWD, 1001, true));
        $this->assertSame([], PureFtpd::loginsToTurn(PureFtpd::withLoginsEnabled(self::PASSWD, 1001, false), 1001, false));
        $this->assertSame(['shop_ftp', 'shop_logs'], PureFtpd::loginsToTurn(PureFtpd::withLoginsEnabled(self::PASSWD, 1001, false), 1001, true));
        $this->assertSame([], PureFtpd::loginsToTurn(self::PASSWD, 100, false));
    }
}
