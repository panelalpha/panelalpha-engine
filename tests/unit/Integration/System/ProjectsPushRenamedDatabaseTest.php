<?php

namespace Tests\Integration\System;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Projects;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A push loads each staging database into the live project's database it maps onto; when the engine renamed that one,
 * the push goes into it under its new name instead of making a second database under the old one.
 */
class ProjectsPushRenamedDatabaseTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_database_renamed_on_the_target_takes_the_push_under_its_new_name(): void
    {
        [$staging, $live] = $this->pair(['stg_wpabc'], ['live_ren1' => ['live_wpabc']]);

        $this->assertSame(['stg_wpabc' => 'live_ren1'], $this->destinations($staging, $live));
    }

    public function test_a_database_under_its_own_name_is_pushed_into_as_before(): void
    {
        [$staging, $live] = $this->pair(['stg_wpabc'], ['live_wpabc' => []]);

        $this->assertSame(['stg_wpabc' => 'live_wpabc'], $this->destinations($staging, $live));
    }

    public function test_a_name_the_target_has_again_keeps_its_own_push(): void
    {
        [$staging, $live] = $this->pair(['stg_wpabc'], ['live_ren1' => ['live_wpabc'], 'live_wpabc' => []]);

        $this->assertSame(['stg_wpabc' => 'live_wpabc'], $this->destinations($staging, $live));
    }

    public function test_a_renamed_database_another_source_maps_onto_stays_that_ones(): void
    {
        [$staging, $live] = $this->pair(['stg_wpabc', 'stg_ren1'], ['live_ren1' => ['live_wpabc']]);

        $this->assertSame(['stg_wpabc' => 'live_wpabc', 'stg_ren1' => 'live_ren1'], $this->destinations($staging, $live));
    }

    public function test_a_source_database_the_target_never_had_is_created_under_the_mapped_name(): void
    {
        [$staging, $live] = $this->pair(['stg_new'], ['live_ren1' => ['live_wpabc']]);

        $this->assertSame(['stg_new' => 'live_new'], $this->destinations($staging, $live));
    }

    public function test_the_push_preflight_checks_the_renamed_database_it_loads_into(): void
    {
        [$staging, $live] = $this->pair(['stg_wpabc'], ['live_ren1' => ['live_wpabc']]);

        $targets = (new \ReflectionMethod(Projects::class, 'pushedTargetDatabases'))->invoke(null, $staging, $live, null);

        $this->assertSame(['live_ren1'], $targets);
    }

    /**
     * @param  list<string>  $sourceDatabases
     * @param  array<string, list<string>>  $targetDatabases  each target database with the names it was renamed from
     * @return array{User, User}
     */
    private function pair(array $sourceDatabases, array $targetDatabases): array
    {
        $live = $this->makeUser('live', ['mysql_prefix' => 'live_']);
        $staging = $this->makeUser('stg', ['mysql_prefix' => 'stg_']);
        foreach ($sourceDatabases as $name) {
            MysqlDatabase::query()->create(['user_id' => $staging->id, 'database' => $name]);
        }
        foreach ($targetDatabases as $name => $renamedFrom) {
            MysqlDatabase::query()->create([
                'user_id' => $live->id,
                'database' => $name,
                'details' => $renamedFrom === [] ? null : [MysqlDatabase::RENAMED_FROM => $renamedFrom],
            ]);
        }

        return [$staging->fresh(), $live->fresh()];
    }

    /** @return array<string, string> */
    private function destinations(User $from, User $to): array
    {
        return (new \ReflectionMethod(Projects::class, 'pushedDatabaseNames'))->invoke(null, $from, $to);
    }
}
