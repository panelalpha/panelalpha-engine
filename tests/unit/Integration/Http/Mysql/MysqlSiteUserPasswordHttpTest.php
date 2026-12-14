<?php

namespace Tests\Integration\Http\Mysql;

use App\Exceptions\ProblemException;
use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Users;
use ArrayObject;
use PDO;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * The password of the MySQL user the project's WordPress connects as is written to DB_PASSWORD of its wp-config.php
 * with the account's: changed on the account alone, the change answered 200 and the site answered 500.
 */
class MysqlSiteUserPasswordHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    /** @var ArrayObject<int, list<string>> */
    private ArrayObject $steps;

    private ?string $wordPressUser = null;

    private ?string $wordPressPassword = 'OldSitePass1';

    private ?RuntimeException $configRefusal = null;

    private bool $accountRefuses = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->steps = new ArrayObject();
        $this->mysql = $this->recordingMysql();
        $mysql = $this->mysql;
        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->app->instance(SiteDatabase::class, new class($this) extends SiteDatabase
        {
            public function __construct(private readonly MysqlSiteUserPasswordHttpTest $test) {}

            public function userOf(User $user): ?string
            {
                return $this->test->wordPressUser();
            }

            public function passwordOf(User $user): ?string
            {
                return $this->test->wordPressPassword();
            }

            public function usePassword(User $user, string $password): void
            {
                $this->test->wordPressPasswordSet($password);
            }
        });
    }

    public function wordPressUser(): ?string
    {
        return $this->wordPressUser;
    }

    public function wordPressPassword(): ?string
    {
        return $this->wordPressPassword;
    }

    public function wordPressPasswordSet(string $password): void
    {
        $this->steps[] = ['wp-config DB_PASSWORD', $password];
        if ($this->configRefusal !== null) {
            throw $this->configRefusal;
        }
    }

    public function test_the_site_gets_the_new_password_of_the_user_it_connects_as(): void
    {
        $this->siteUser();

        $this->putJson('/api/projects/shop/mysql/users/wpu1/change-password', ['password' => 'NewSitePass1'])->assertOk();

        $this->assertSame([
            ['wp-config DB_PASSWORD', 'NewSitePass1'],
            ['changeUserPassword', 'shop_wpu1', 'NewSitePass1'],
        ], $this->steps->getArrayCopy());
    }

    public function test_a_wp_config_that_cannot_be_written_leaves_the_password_unchanged(): void
    {
        $this->siteUser();
        $this->configRefusal = new RuntimeException('wp-config.php is not writable');

        $this->putJson('/api/projects/shop/mysql/users/wpu1/change-password', ['password' => 'NewSitePass1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', fn (string $message): bool => str_contains($message, 'wp-config.php is not writable'));

        $this->assertSame([['wp-config DB_PASSWORD', 'NewSitePass1']], $this->steps->getArrayCopy());
    }

    public function test_a_password_the_server_refuses_puts_the_old_one_back_in_wp_config(): void
    {
        $this->siteUser();
        $this->accountRefuses = true;

        $this->putJson('/api/projects/shop/mysql/users/wpu1/change-password', ['password' => 'NewSitePass1'])->assertUnprocessable();

        $this->assertSame([
            ['wp-config DB_PASSWORD', 'NewSitePass1'],
            ['changeUserPassword', 'shop_wpu1', 'NewSitePass1'],
            ['wp-config DB_PASSWORD', 'OldSitePass1'],
        ], $this->steps->getArrayCopy());
    }

    public function test_another_user_of_a_wordpress_project_leaves_wp_config_alone(): void
    {
        $shop = $this->siteUser();
        $shop->mysqlUsers()->create(['user' => 'shop_extra']);

        $this->putJson('/api/projects/shop/mysql/users/extra/change-password', ['password' => 'NewExtraPass1'])->assertOk();

        $this->assertSame([['changeUserPassword', 'shop_extra', 'NewExtraPass1']], $this->steps->getArrayCopy());
    }

    private function siteUser(): User
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_wpu1']);
        $this->wordPressUser = 'shop_wpu1';

        return $shop;
    }

    /** A sites-db whose password changes land in the same step list as the wp-config writes. */
    private function recordingMysql(): RecordingMysql
    {
        $steps = $this->steps;
        $refuses = fn (): bool => $this->accountRefuses;

        return new class($steps, $refuses) extends RecordingMysql
        {
            /** @param ArrayObject<int, list<string>> $steps */
            public function __construct(private readonly ArrayObject $steps, private readonly \Closure $refuses)
            {
                parent::__construct();
            }

            public function users(): Users
            {
                return new class(new PDO('sqlite::memory:'), $this->steps, $this->refuses) extends Users
                {
                    /** @param ArrayObject<int, list<string>> $steps */
                    public function __construct(PDO $pdo, private readonly ArrayObject $steps, private readonly \Closure $refuses)
                    {
                        parent::__construct($pdo, '%');
                    }

                    public function changeUserPassword(string $name, string $password): void
                    {
                        $this->steps[] = ['changeUserPassword', $name, $password];
                        if (($this->refuses)()) {
                            throw ProblemException::one('user', 'mysql_user_refused', 'sites-db refused the statement.');
                        }
                    }
                };
            }
        };
    }
}
