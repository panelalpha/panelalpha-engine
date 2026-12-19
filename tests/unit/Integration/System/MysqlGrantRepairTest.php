<?php

namespace Tests\Integration\System;

use App\Models\MysqlSsoUser;
use App\Models\MysqlUser;
use App\Models\User;
use App\System\Services\Mysql\GrantRepair;
use App\System\Services\Mysql\Privileges;
use Illuminate\Support\Facades\Log;
use PDO;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * Every project and phpMyAdmin MySQL user has its wildcard database grants granted again escaped, and a project user
 * named `sso_*` loses each database its project does not own; one user that fails does not stop the others.
 */
class MysqlGrantRepairTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->mysql = new RecordingMysql;
    }

    public function test_every_project_and_phpmyadmin_user_has_its_wildcard_grants_escaped(): void
    {
        $shop = $this->projectWithDatabases('shop', ['shop_a']);
        MysqlUser::create(['user_id' => $shop->id, 'user' => 'shop_u1']);
        MysqlSsoUser::create(['user_id' => $shop->id, 'username' => 'sso_shop']);
        $this->mysql->wildcardGrants = ['shop_u1' => ['shop_a']];

        $result = (new GrantRepair($this->mysql))->repair();

        $this->assertSame(['escaped' => 1, 'exposing_projects' => []], $result);
        $this->assertSame([
            ['escapeWildcardGrants', 'shop_u1'],
            ['escapeWildcardGrants', 'sso_shop'],
        ], $this->mysql->recorded());
    }

    /**
     * A project named `sso` that made `sso_shop` as its own MySQL user was granted every database of `shop` by shop's
     * phpMyAdmin sign-in; those go, its own database stays.
     */
    public function test_a_project_user_named_as_a_phpmyadmin_account_loses_the_databases_of_other_projects(): void
    {
        $this->projectWithDatabases('shop', ['shop_a', 'shop_b']);
        $sso = $this->projectWithDatabases('sso', ['sso_own']);
        MysqlUser::create(['user_id' => $sso->id, 'user' => 'sso_shop']);
        MysqlSsoUser::create(['user_id' => $sso->id, 'username' => 'sso_shop']);
        $this->mysql->grants = ['sso_shop' => ['sso_own' => 'ALL PRIVILEGES', 'shop_a' => 'ALL PRIVILEGES', 'shop_b' => 'ALL PRIVILEGES']];
        Log::spy();

        $result = (new GrantRepair($this->mysql))->repair();

        $this->assertSame(['sso'], $result['exposing_projects']);
        $this->assertSame([
            ['revokeAllOnDatabase', 'sso_shop', 'shop_a'],
            ['revokeAllOnDatabase', 'sso_shop', 'shop_b'],
            ['escapeWildcardGrants', 'sso_shop'],
        ], $this->mysql->recorded());
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $context['project'] === 'sso' && $context['databases'] === ['shop_a', 'shop_b'],
        )->once();
    }

    public function test_a_project_user_named_as_a_phpmyadmin_account_holding_only_its_own_databases_is_not_reported(): void
    {
        $sso = $this->projectWithDatabases('sso', ['sso_own']);
        MysqlUser::create(['user_id' => $sso->id, 'user' => 'sso_shop']);
        $this->mysql->grants = ['sso_shop' => ['sso_own' => 'ALL PRIVILEGES']];

        $result = (new GrantRepair($this->mysql))->repair();

        $this->assertSame([], $result['exposing_projects']);
        $this->assertSame([['escapeWildcardGrants', 'sso_shop']], $this->mysql->recorded());
    }

    public function test_a_user_that_fails_is_logged_and_the_others_are_still_repaired(): void
    {
        $shop = $this->projectWithDatabases('shop', ['shop_a']);
        MysqlUser::create(['user_id' => $shop->id, 'user' => 'shop_u1']);
        MysqlUser::create(['user_id' => $shop->id, 'user' => 'shop_u2']);
        $mysql = new class extends RecordingMysql
        {
            public function privileges(): Privileges
            {
                $privileges = parent::privileges();

                return new class($privileges) extends Privileges
                {
                    public function __construct(private readonly Privileges $inner)
                    {
                        parent::__construct(new PDO('sqlite::memory:'), '%');
                    }

                    public function escapeWildcardGrants(string $user): array
                    {
                        if ($user === 'shop_u1') {
                            throw new RuntimeException('sites-db went away');
                        }

                        return $this->inner->escapeWildcardGrants($user);
                    }
                };
            }
        };
        Log::spy();

        (new GrantRepair($mysql))->repair();

        $this->assertSame([['escapeWildcardGrants', 'shop_u2']], $mysql->recorded());
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $context['user'] === 'shop_u1' && $context['error'] === 'sites-db went away',
        )->once();
    }

    /** @param list<string> $databases */
    private function projectWithDatabases(string $username, array $databases): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        foreach ($databases as $database) {
            $user->mysqlDatabases()->create(['database' => $database]);
        }

        return $user->refresh();
    }
}
