<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\RuntimeSidecars;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Laravel Sail names its app service `laravel.test`: `.test` is the reserved
 * domain the name ends in, not a test suite. Read as a test variant, every
 * datastore only it depends on was dropped as part of a suite (Kanka lost
 * mariadb, redis and meilisearch and kept only minio and thumbor).
 */
class SailAppServiceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function kanka(bool $backingOnly): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 3).'/fixtures/compose/kanka-sail-compose.yml');

        return RuntimeSidecars::fromYaml($raw, $backingOnly, null, 'github.com/owlchester/kanka');
    }

    public function test_the_datastores_sails_app_depends_on_are_kept(): void
    {
        $result = self::kanka(false);

        $this->assertSame(
            ['mariadb', 'redis', 'minio', 'thumbor', 'thumbor-nginx', 'meilisearch'],
            array_keys($result['services'])
        );
        $this->assertSame([], $result['dropped_test_services'] ?? []);
    }

    public function test_the_backing_services_of_a_sail_template_are_kept(): void
    {
        $result = self::kanka(true);

        $this->assertSame(['mariadb', 'redis', 'minio', 'thumbor', 'meilisearch'], array_keys($result['services']));
        $this->assertSame([], $result['dropped_test_services'] ?? []);
    }

    public function test_sails_app_service_environment_is_harvested_like_any_app_service(): void
    {
        $this->assertSame('off', self::kanka(false)['app_env']['XDEBUG_MODE'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function hostnameStyleAppNames(): array
    {
        return [
            'sail' => ['laravel.test'],
            'renamed sail' => ['kanka.test'],
            'upper case' => ['Laravel.TEST'],
        ];
    }

    #[DataProvider('hostnameStyleAppNames')]
    public function test_an_app_named_like_a_test_host_keeps_its_database(string $app): void
    {
        $result = RuntimeSidecars::fromYaml(self::sail($app), false, null, 'github.com/acme/shop');

        $this->assertSame(['mysql', 'redis'], array_keys($result['services']));
    }

    /** @return array<string, array{string}> */
    public static function variantsRunForATestSuite(): array
    {
        return [
            'dash' => ['app-test'],
            'underscore' => ['app_test'],
            'leading word' => ['test.app'],
            'plural' => ['tests'],
            'e2e host' => ['app-e2e.test'],
            'test host of a test' => ['test.test'],
        ];
    }

    #[DataProvider('variantsRunForATestSuite')]
    public function test_a_database_only_a_test_variant_uses_is_still_dropped(string $variant): void
    {
        $result = RuntimeSidecars::fromYaml(self::sail($variant), false, null, 'github.com/acme/shop');

        $this->assertSame([], array_keys($result['services']));
        $this->assertSame(['mysql', 'redis'], $result['dropped_test_services']);
    }

    private static function sail(string $app): string
    {
        return <<<YAML
        services:
          {$app}:
            build:
              context: ./vendor/laravel/sail/runtimes/8.4
              args:
                WWWGROUP: '\${WWWGROUP}'
            image: sail-8.4/app
            environment:
              LARAVEL_SAIL: 1
            volumes:
              - '.:/var/www/html'
            depends_on: [mysql, redis]
          mysql:
            image: 'mysql/mysql-server:8.0'
            environment:
              MYSQL_ROOT_PASSWORD: '\${DB_PASSWORD}'
              MYSQL_DATABASE: '\${DB_DATABASE}'
            volumes:
              - 'sail-mysql:/var/lib/mysql'
          redis:
            image: 'redis:alpine'
            volumes:
              - 'sail-redis:/data'
        volumes:
          sail-mysql:
          sail-redis:
        YAML;
    }
}
