<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\GatedDependencies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GatedDependenciesTest extends TestCase
{
    /** kubeflow/hub */
    private const HUB = [
        'model-registry' => ['image' => 'hub/server', 'depends_on' => ['${DB_TYPE:-mysql}']],
        'mysql' => ['image' => 'mysql:8.3', 'profiles' => ['mysql']],
        'postgres' => ['image' => 'postgres:16', 'profiles' => ['postgres']],
    ];

    /**
     * @param  array<string, list<?string>>  $env
     */
    #[DataProvider('databases')]
    public function test_the_database_the_app_depends_on_is_started_and_the_other_is_not(array $env, string $database): void
    {
        $services = self::HUB;
        unset($services[$database]['profiles']);

        $this->assertSame(
            ['compose' => ['services' => $services], 'started' => [$database]],
            GatedDependencies::started(['services' => self::HUB], $env)
        );
    }

    /**
     * @return iterable<string, array{array<string, list<?string>>, string}>
     */
    public static function databases(): iterable
    {
        yield 'nothing set' => [[], 'mysql'];
        yield 'in .env' => [['DB_TYPE' => ['postgres']], 'postgres'];
        yield 'in .env.example' => [['DB_TYPE' => ['postgres', null]], 'postgres'];
        yield 'in the account variables' => [['DB_TYPE' => [null, 'postgres']], 'postgres'];
        yield 'the account variable wins' => [['DB_TYPE' => ['mysql', 'postgres']], 'postgres'];
    }

    /**
     * @param  array<string, mixed>  $app
     */
    #[DataProvider('references')]
    public function test_every_reference_compose_refuses_to_start_without_counts(array $app): void
    {
        $this->assertSame(['db'], self::started([
            'app' => ['image' => 'app'] + $app,
            'db' => ['image' => 'postgres', 'profiles' => ['db']],
        ]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function references(): iterable
    {
        yield 'depends_on' => [['depends_on' => ['db']]];
        yield 'depends_on with a condition' => [['depends_on' => ['db' => ['condition' => 'service_healthy']]]];
        yield 'links' => [['links' => ['db:database']]];
        yield 'volumes_from' => [['volumes_from' => ['db:ro']]];
        yield 'network_mode' => [['network_mode' => 'service:db']];
    }

    public function test_a_dependency_of_a_dependency_is_started_too(): void
    {
        $this->assertSame(['cache', 'store'], self::started([
            'app' => ['image' => 'app', 'depends_on' => ['cache']],
            'cache' => ['image' => 'redis', 'depends_on' => ['store'], 'profiles' => ['cache']],
            'store' => ['image' => 'redis', 'profiles' => ['store']],
        ]));
    }

    public function test_a_dependency_of_a_service_the_project_enables_is_started(): void
    {
        $services = [
            'worker' => ['image' => 'app', 'depends_on' => ['queue'], 'profiles' => ['worker']],
            'queue' => ['image' => 'redis', 'profiles' => ['queue']],
        ];

        $this->assertSame([], self::started($services));
        $this->assertSame(['queue'], self::started($services, ['COMPOSE_PROFILES' => ['admin, worker']]));
    }

    /**
     * @param  array<string, mixed>  $services
     */
    #[DataProvider('filesComposeAccepts')]
    public function test_a_file_compose_accepts_stays_as_it_is(array $services): void
    {
        $this->assertSame(
            ['compose' => ['services' => $services], 'started' => []],
            GatedDependencies::started(['services' => $services], [])
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function filesComposeAccepts(): iterable
    {
        $console = ['image' => 'adminer', 'profiles' => ['tools']];
        yield 'a console nothing needs' => [['app' => ['image' => 'app'], 'console' => $console]];
        yield 'a dependency that is not required' => [[
            'app' => ['image' => 'app', 'depends_on' => ['console' => ['condition' => 'service_started', 'required' => false]]],
            'console' => $console,
        ]];
        yield 'a service nothing starts' => [[
            'app' => ['image' => 'app'],
            'report' => ['image' => 'app', 'depends_on' => ['console'], 'profiles' => ['report']],
            'console' => $console,
        ]];
        yield 'no map' => [['app' => null, 'console' => $console]];
    }

    /**
     * @param  array<string, mixed>  $services
     * @param  array<string, list<?string>>  $env
     * @return list<string>
     */
    private static function started(array $services, array $env = []): array
    {
        return GatedDependencies::started(['services' => $services], $env)['started'];
    }
}
