<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\MysqlDatabase;
use App\Models\PgsqlDatabase;
use App\System\Project\Backup\RestoredDatabaseOwner;
use App\System\Services\Mysql;
use App\System\Services\Pgsql\ProjectDatabases;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

class RestoredDatabaseOwnerTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    /** @return array<string, array{0: class-string<Model>, 1: list<string>, 2: string}> */
    public static function servers(): array
    {
        return [
            'mysql' => [MysqlDatabase::class, Mysql::RESERVED_DATABASES, 'mysql'],
            'pgsql' => [PgsqlDatabase::class, ProjectDatabases::RESERVED_NAMES, 'postgres'],
        ];
    }

    /**
     * @param  class-string<Model>  $rows
     * @param  list<string>  $reserved
     */
    #[DataProvider('servers')]
    public function test_only_a_name_the_project_could_have_made_is_taken(string $rows, array $reserved, string $serversOwn): void
    {
        $alice = $this->makeUser('alice', ['mysql_prefix' => 'alice_']);
        $bob = $this->makeUser('bob', ['mysql_prefix' => 'bob_']);
        $rows::query()->create(['user_id' => $bob->id, 'database' => 'bob_wp']);
        $rows::query()->create(['user_id' => $alice->id, 'database' => 'alice_shop']);

        RestoredDatabaseOwner::refuseUnlessTheProjects($alice, 'alice_app', $rows, $reserved);
        RestoredDatabaseOwner::refuseUnlessTheProjects($alice, 'alice_shop', $rows, $reserved);

        foreach (['bob_wp', $serversOwn, 'carol_crm'] as $name) {
            try {
                RestoredDatabaseOwner::refuseUnlessTheProjects($alice, $name, $rows, $reserved);
                $this->fail("{$name} was taken as alice's");
            } catch (\RuntimeException $e) {
                $this->assertSame("The database {$name} is not one of this project's, so nothing was restored into it.", $e->getMessage());
            }
        }
    }
}
