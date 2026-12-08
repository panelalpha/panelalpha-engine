<?php

namespace Tests\Unit\Deploy\Sidecar;

use App\Lib\Deploy\Sidecar\EnvSidecars;
use PHPUnit\Framework\TestCase;

/**
 * An account's own `DATABASE_URL` at localhost makes the engine start a companion database and point the generated
 * env at it; the account's value, laid over that env verbatim, sent the app back to localhost, where nothing runs
 * inside its container (github.com/themarshallproject/klaxon: release refused on the loopback port 5432, Monitoring problem
 * group b1090c6ba3dfa2d1). This is how the engine tells its own move from a value the account chose on purpose.
 */
class EnvSidecarsPointsAtItsSidecarTest extends TestCase
{
    public function test_the_account_url_moved_to_its_companion_is_recognised(): void
    {
        $own = 'postgres://klaxon:secret@localhost/klaxon';

        $this->assertTrue(EnvSidecars::pointsAtItsSidecar($own, 'postgres://klaxon:secret@db:5432/klaxon'));
        $moved = EnvSidecars::fromVariables(['DATABASE_URL' => $own])['env']['DATABASE_URL'];
        $this->assertTrue(EnvSidecars::pointsAtItsSidecar($own, $moved), 'what fromVariables() itself writes');
    }

    /** The companion settles the credentials: a user and database the URL left out, MySQL's root, Redis' index. */
    public function test_what_the_companion_settled_itself_still_matches(): void
    {
        foreach ([
            ['postgres://localhost:5432', 'postgres://app:app@db:5432/app'],
            ['mysql://root:pw@localhost/shop', 'mysql://app:app@db:3306/shop'],
            ['redis://:pw@localhost:6379/2', 'redis://redis:6379/0'],
            ['postgresql://u:p@postgres/app', 'postgres://u:p@db:5432/app'],
        ] as [$own, $moved]) {
            $key = str_starts_with($own, 'redis') ? 'REDIS_URL' : 'DATABASE_URL';
            $written = EnvSidecars::fromVariables([$key => $own])['env'][$key];

            $this->assertTrue(EnvSidecars::pointsAtItsSidecar($own, $moved), $own);
            $this->assertTrue(EnvSidecars::pointsAtItsSidecar($own, $written), "{$own}, as fromVariables() writes it");
        }
    }

    public function test_another_database_is_the_accounts_choice(): void
    {
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('postgres://klaxon:secret@localhost/klaxon', 'postgres://klaxon:secret@db:5432/other'));
    }

    public function test_a_managed_or_unrelated_address_is_never_replaced(): void
    {
        // A real server elsewhere: the engine starts nothing for it, and the account's value stands.
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('postgres://u:p@db.example.com/app', 'postgres://u:p@db:5432/app'));
        // Another engine, the same host, or something that is not a URL.
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('postgres://u:p@localhost/app', 'mysql://u:p@db:3306/app'));
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('postgres://u:p@localhost/app', 'postgres://u:p@localhost:5432/app'));
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('postgres://u:p@localhost/app', 'postgres://u:p@db.example.com:5432/app'));
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('postgres://u:p@localhost/app', 'production'));
        $this->assertFalse(EnvSidecars::pointsAtItsSidecar('production', 'postgres://u:p@db:5432/app'));
    }
}
