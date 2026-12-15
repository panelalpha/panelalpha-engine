<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\SftpAccount;
use App\System;
use App\System\Services\Sftp;
use ArrayObject;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * An SFTP login always opens on the project home. A `directory` asked for on create was dropped without a word, so a
 * login meant for one folder got the whole home; a field the body does not take is refused by name instead.
 */
class SftpAccountUnknownFieldHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ArrayObject $rebuilds;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->rebuilds = new ArrayObject;
        $this->app->instance(System::class, new class($this->rebuilds) extends System
        {
            public function __construct(private ArrayObject $rebuilds) {}

            public function sftp(): Sftp
            {
                return new class($this, $this->rebuilds) extends Sftp
                {
                    public function __construct(System $system, private ArrayObject $rebuilds)
                    {
                        parent::__construct($system);
                    }

                    public function killSessions(array $logins): int
                    {
                        return 0;
                    }

                    public function rebuildSftpAccounts(): void
                    {
                        $this->rebuilds->append('rebuild');
                    }
                };
            }
        });
        $this->makeUser('alice');
    }

    public function test_a_directory_on_create_is_refused_by_name_and_nothing_is_created(): void
    {
        $response = $this->postJson('/api/projects/alice/sftp-accounts', [
            'username' => 'alice_huntdir',
            'auth_method' => 'password',
            'password' => 'secret-pass',
            'directory' => '/project/public',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonPath('problems.0.field', 'directory');
        $response->assertJsonPath('problems.0.code', 'unknown_field');
        $this->assertSame(0, SftpAccount::query()->count());
        $this->assertSame([], $this->rebuilds->getArrayCopy());
    }

    public function test_the_documented_fields_still_create_an_account(): void
    {
        $this->postJson('/api/projects/alice/sftp-accounts', [
            'username' => 'alice_backup',
            'auth_method' => 'password',
            'password' => 'secret-pass',
            'public_key' => null,
        ])->assertSuccessful();

        $this->assertSame(['alice_backup'], SftpAccount::query()->pluck('username')->all());
    }

    public function test_the_mcp_name_for_the_login_is_still_taken(): void
    {
        $this->postJson('/api/projects/alice/sftp-accounts', [
            'sftp_username' => 'backup',
            'auth_method' => 'password',
            'password' => 'secret-pass',
        ])->assertSuccessful();

        $this->assertSame(['alice_backup'], SftpAccount::query()->pluck('username')->all());
    }
}
