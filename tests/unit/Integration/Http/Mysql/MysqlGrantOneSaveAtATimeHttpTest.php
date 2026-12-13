<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Privileges;
use ArrayObject;
use Illuminate\Support\Facades\Cache;
use PDO;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A save of a grant is a REVOKE and then a GRANT, so saves of one user's grant on one database run one at a time:
 * concurrent ones could leave the union of two, more than any of them asked for.
 */
class MysqlGrantOneSaveAtATimeHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** The lock a save of shop_one's grant on shop_main holds. */
    private const LOCK = 'mysql-grant:shop_one:shop_main';

    /** @var ArrayObject<int, array{string, bool}> each save, and whether another could take the grant's lock meanwhile */
    private ArrayObject $saves;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_one']);
        $shop->mysqlDatabases()->create(['database' => 'shop_main']);

        $this->saves = new ArrayObject;
        $mysql = new class($this->saves) extends RecordingMysql
        {
            public function __construct(private readonly ArrayObject $saves)
            {
                parent::__construct();
            }

            public function privileges(): Privileges
            {
                return new class(new PDO('sqlite::memory:'), $this->saves) extends Privileges
                {
                    public function __construct(PDO $pdo, private readonly ArrayObject $saves)
                    {
                        parent::__construct($pdo, '%');
                    }

                    public function updatePrivileges(string $user, string $database, string $privileges): void
                    {
                        $other = Cache::lock('mysql-grant:'.$user.':'.$database, 5);
                        $free = $other->get();
                        if ($free) {
                            $other->release();
                        }
                        $this->saves[] = [$privileges, $free];
                    }

                    public function revokeAllOnDatabase(string $user, string $database): void
                    {
                        $other = Cache::lock('mysql-grant:'.$user.':'.$database, 5);
                        $free = $other->get();
                        if ($free) {
                            $other->release();
                        }
                        $this->saves[] = ['revoke', $free];
                    }
                };
            }
        };
        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly Mysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->app->instance(SiteDatabase::class, new class extends SiteDatabase
        {
            public function nameOf(User $user): ?string
            {
                return null;
            }
        });
    }

    public function test_a_save_holds_the_grant_while_it_revokes_and_grants(): void
    {
        $this->putJson('/api/projects/shop/mysql/privileges/one/main', ['privileges' => 'SELECT'])
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertSame([['SELECT', false]], $this->saves->getArrayCopy(), 'no other save could take the grant meanwhile');
        $this->assertTrue(Cache::lock(self::LOCK, 5)->get(), 'the lock is given back after the save');
    }

    public function test_a_save_that_cannot_take_the_grant_in_time_changes_nothing(): void
    {
        config(['mysql.grant_lock_wait_seconds' => 0]);
        $held = Cache::lock(self::LOCK, 30);
        $this->assertTrue($held->get());

        $this->putJson('/api/projects/shop/mysql/privileges/one/main', ['privileges' => 'INSERT'])
            ->assertStatus(409)
            ->assertJsonPath('message', "Another change of the privileges of 'shop_one' on 'shop_main' is still running; try again when it has finished.");

        $this->assertSame([], $this->saves->getArrayCopy());
        $held->release();
    }

    /**
     * A revoke sent while a save holds the grant waits for it as a save does, so the save's GRANT cannot put back what
     * the revoke took.
     */
    public function test_a_revoke_holds_the_grant_and_waits_for_a_save_that_has_it(): void
    {
        config(['mysql.grant_lock_wait_seconds' => 0]);
        $held = Cache::lock(self::LOCK, 30);
        $this->assertTrue($held->get());

        $this->deleteJson('/api/projects/shop/mysql/privileges/one/main')
            ->assertStatus(409)
            ->assertJsonPath('message', "Another change of the privileges of 'shop_one' on 'shop_main' is still running; try again when it has finished.");
        $this->assertSame([], $this->saves->getArrayCopy(), 'nothing is revoked while a save has the grant');

        $held->release();
        $this->deleteJson('/api/projects/shop/mysql/privileges/one/main')->assertOk()->assertExactJson(['success' => true]);

        $this->assertSame([['revoke', false]], $this->saves->getArrayCopy(), 'no save could take the grant meanwhile');
    }
}
