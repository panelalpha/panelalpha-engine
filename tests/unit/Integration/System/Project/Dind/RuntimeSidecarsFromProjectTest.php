<?php

namespace Tests\Integration\System\Project\Dind;

use App\System\Project\Dind\ProjectFiles;
use App\System\Project\Dind\RuntimeSidecars;
use PHPUnit\Framework\TestCase;
use Tests\Support\RuntimeSidecarsFromProjectFixtures;

/**
 * Ticket 04: a recipe repo (framework/Dockerfile/Railpack strategy, not the
 * compose strategy) that ships its own local-dev compose file -- a Postgres
 * sidecar beside an `app` service built from the repo's own root, Sail-
 * or Symfony-Docker-shaped.
 *
 * {@see RuntimeSidecars::runtimeSidecarsFromProject()} only ever *reads*
 * that file through {@see ProjectFiles::read()} to harvest its backing
 * services; nothing in this class writes anything, which is what makes the
 * three promises here (no stray stash file, the sidecar survives, the
 * client's own compose file is untouched) hold simultaneously -- proven here
 * by driving the real method rather than asserting the absence of a write
 * by reading the source.
 */
class RuntimeSidecarsFromProjectTest extends TestCase
{
    use RuntimeSidecarsFromProjectFixtures;

    /**
     * @param array<string, string> $files name => contents, written to a real
     *        directory because the template glob reads the disk
     * @return array{services: array<string, mixed>, volumes: array<string, mixed>, env: array<string, string>}
     */
    private function sidecarsFromFiles(array $files): array
    {
        $dir = sys_get_temp_dir() . '/pa-sidecars-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $byPath = [];
        foreach ($files as $name => $contents) {
            file_put_contents($dir . '/' . $name, $contents);
            $byPath[$dir . '/' . $name] = $contents;
        }
        try {
            return (new RuntimeSidecars($this->stubbedDind($this->stubbedSystem($byPath))))->runtimeSidecarsFromProject($dir);
        } finally {
            array_map('unlink', glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: []);
            rmdir($dir);
        }
    }

    /**
     * Zerobyte: every service kept from its workstation file was
     * its e2e suite. Dropping them must not drop the production variant's env too.
     */
    public function test_a_workstation_file_left_with_only_a_test_suite_still_gives_the_app_its_env(): void
    {
        $result = $this->sidecarsFromFiles([
            'compose.yaml' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/compose/zerobyte-compose.yaml'),
        ]);

        $this->assertSame([], $result['services']);
        $this->assertSame('debug', $result['app_env']['LOG_LEVEL'] ?? null);
        $this->assertArrayHasKey('APP_SECRET', $result['app_env']);
        $this->assertArrayNotHasKey('NODE_ENV', $result['app_env']);

        $decision = (new RuntimeSidecars($this->stubbedDind($this->stubbedSystem([]))))
            ->mergeRuntimeSidecars(['env' => ['LOG_LEVEL' => 'info']], $result);
        $this->assertSame('info', $decision['env']['LOG_LEVEL'], 'what the strategy generates still wins');
        $this->assertArrayHasKey('APP_SECRET', $decision['env']);
        $this->assertArrayNotHasKey('depends_on', $decision);
    }

    /** databasement: its workstation file is a matrix of four SQL engines, its .env names the one the app uses. */
    public function test_a_dropped_test_matrix_leaves_the_database_env_names_to_env(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.yml' => <<<'YAML'
            services:
              app:
                build: .
                volumes: ['./:/app']
              mysql:
                image: mysql:8
              postgres:
                image: postgres:16
              mariadb:
                image: mariadb:11
              sqlserver:
                image: mcr.microsoft.com/mssql/server:2022-latest
            YAML,
            '.env.example' => "DB_CONNECTION=mysql\nDB_HOST=mysql\nDB_DATABASE=databasement\nDB_USERNAME=app\nDB_PASSWORD=secret\n",
        ]);

        $this->assertSame(['db'], array_keys($result['services']));
        $this->assertSame('db', $result['env']['DB_HOST'] ?? null);
    }

    /** LinkAce's shape, reduced: a workstation stack beside a production one. */
    private const LINKACE_DEV = <<<'YAML'
    name: linkace_dev
    services:
      db:
        image: docker.io/library/mariadb:12.0
        environment:
          - MYSQL_ROOT_PASSWORD=${DB_PASSWORD}
          - MYSQL_DATABASE=${DB_DATABASE}
      pg-db:
        image: docker.io/library/postgres:17
        environment:
          - POSTGRES_PASSWORD=${DB_PASSWORD}
      php:
        build:
          context: .
          dockerfile: ./resources/docker/dockerfiles/development.Dockerfile
        depends_on: [db]
        volumes:
          - .:/app:delegated
      caddy:
        image: docker.io/library/caddy:2
        depends_on: [php]
        volumes:
          - .:/app:delegated
      buggregator:
        image: ghcr.io/buggregator/server:latest
        ports:
          - "8000:8000"
        depends_on: [php]
    YAML;

    private const LINKACE_PRODUCTION = <<<'YAML'
    services:
      app:
        image: docker.io/linkace/linkace:latest
        depends_on: [db, redis]
      db:
        image: docker.io/library/mariadb:12.0
        environment:
          - MYSQL_ROOT_PASSWORD=${DB_PASSWORD}
          - MYSQL_DATABASE=${DB_DATABASE}
        volumes:
          - db:/var/lib/mysql
      redis:
        image: docker.io/library/redis:8.2
    volumes:
      db:
    YAML;

    public function test_a_production_compose_beats_the_development_one(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.yml' => self::LINKACE_DEV,
            'docker-compose.production.yml' => self::LINKACE_PRODUCTION,
        ]);

        $this->assertSame(['db', 'redis'], array_keys($result['services']));
    }

    /** Apache Allura names its production stack `docker-compose-prod.yml`, with a hyphen instead of a dot. */
    public function test_a_hyphenated_production_compose_beats_the_development_one(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.yml' => self::LINKACE_DEV,
            'docker-compose-prod.yml' => self::LINKACE_PRODUCTION,
        ]);

        $this->assertSame(['db', 'redis'], array_keys($result['services']));
    }

    /** Widening the glob to hyphenated names must not read an override as a stack template. */
    public function test_a_hyphenated_override_is_not_a_template(): void
    {
        // The workstation file keeps nothing, so the template ladder runs and would adopt the override.
        $result = $this->sidecarsFromFiles([
            'docker-compose.yml' => "services:\n  web:\n    build: .\n    volumes:\n      - .:/app\n"
                ."  mailpit:\n    image: axllent/mailpit:latest\n",
            'docker-compose-override.yml' => "services:\n  redis:\n    image: docker.io/library/redis:8.2\n",
        ]);

        $this->assertArrayNotHasKey('redis', $result['services']);
    }

    public function test_without_a_production_compose_the_development_one_still_supplies_the_database(): void
    {
        $result = $this->sidecarsFromFiles(['docker-compose.yml' => self::LINKACE_DEV]);

        $this->assertArrayHasKey('db', $result['services']);
        $this->assertArrayNotHasKey('buggregator', $result['services'], 'a debug server is workstation tooling');
    }

    /** Glob order put `.dev` first; the neutral file is the better description. */
    public function test_a_development_template_is_read_after_a_neutral_one(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.dev.yml' => "services:\n  mysql:\n    image: mysql:8\n",
            'docker-compose.stack.yml' => "services:\n  postgres:\n    image: postgres:16\n",
        ]);

        $this->assertSame(['postgres'], array_keys($result['services']));
    }

    /**
     * Playerr from an archive: no repository URL to match, but its own
     * docker-compose.yml builds `playerr` from the root, so the casaos and
     * github variants of that service are the app, not backing services.
     */
    public function test_a_variant_of_the_root_build_is_not_a_backing_service_without_a_repository(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.yml' => "services:\n  playerr:\n    build: .\n    container_name: playerr\n"
                . "    ports:\n      - \"2727:2727\"\n    volumes:\n      - ./config:/app/config\n",
            'docker-compose.casaos.yml' => "services:\n  playerr:\n    image: playerr:latest\n    container_name: playerr\n"
                . "    network_mode: bridge\n    ports:\n      - \"2727:2727\"\n",
            'docker-compose.github.yml' => "services:\n  playerr:\n    image: maikboarder/playerr:latest\n    container_name: playerr\n"
                . "    ports:\n      - \"2727:2727\"\n",
        ]);

        $this->assertSame([], $result['services']);
    }

    public function test_a_template_datastore_beside_the_root_build_is_still_kept(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.yml' => "services:\n  web:\n    build:\n      context: ./\n    volumes:\n      - .:/app\n",
            'docker-compose.example.yml' => "services:\n  web:\n    image: acme/shop:1\n  cache:\n    image: redis:7\n",
        ]);

        $this->assertSame(['cache'], array_keys($result['services']));
    }

    public function test_a_development_template_still_speaks_when_it_is_the_only_one(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.dev.yml' => "services:\n  mysql:\n    image: mysql:8\n",
        ]);

        $this->assertSame(['mysql'], array_keys($result['services']));
    }

    /**
     * Kanboard ships one sample stack per database. SQLite is its default; taking the MySQL sample switched it to
     * MariaDB, where its own migrations fail on a fresh schema, and every page was the migration error.
     */
    public function test_per_database_variants_beside_a_sqlite_one_add_no_database(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.mysql.yml' => self::KANBOARD_APP
                . "    environment:\n      DATABASE_URL: mysql://kanboard:kanboard-secret@db/kanboard\n"
                . "  db:\n    image: mariadb:lts\n    environment:\n      MYSQL_DATABASE: kanboard\n",
            'docker-compose.postgres.yml' => self::KANBOARD_APP
                . "    environment:\n      DATABASE_URL: postgres://kanboard:kanboard123@db/kanboard\n"
                . "  db:\n    image: postgres:16\n    environment:\n      POSTGRES_DB: kanboard\n",
            'docker-compose.sqlite.yml' => self::KANBOARD_APP,
        ]);

        $this->assertSame([], $result['services']);
        $this->assertArrayNotHasKey('DATABASE_URL', $result['env']);
    }

    public function test_a_database_variant_with_no_sqlite_alternative_still_supplies_the_database(): void
    {
        $result = $this->sidecarsFromFiles([
            'docker-compose.mysql.yml' => self::KANBOARD_APP
                . "  db:\n    image: mariadb:lts\n    environment:\n      MYSQL_DATABASE: kanboard\n",
        ]);

        $this->assertArrayHasKey('db', $result['services']);
    }

    /**
     * todo-list-app (PA-598): `app` is `node:22-alpine` on `./:/app`, no `build:`. The Dockerfile build in its
     * place needs its MYSQL_DB, or it exits with ER_NO_DB_ERROR; the credentials are the kept mysql's.
     */
    public function test_a_stock_image_app_service_gives_the_build_its_database_name(): void
    {
        $result = $this->sidecarsFromFiles([
            'compose.yaml' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/compose/todo-list-app-compose.yaml'),
        ]);

        $this->assertSame(['mysql'], array_keys($result['services']));
        $decision = (new RuntimeSidecars($this->stubbedDind($this->stubbedSystem([]))))
            ->mergeRuntimeSidecars(['env' => []], $result);

        $env = $decision['env'];
        $this->assertSame('todos', $env['MYSQL_DB'] ?? null);
        $this->assertSame('mysql', $env['MYSQL_HOST'] ?? null);
        $this->assertSame($result['env']['MYSQL_USER'], $env['MYSQL_USER'] ?? null);
        $this->assertSame($result['env']['MYSQL_PASSWORD'], $env['MYSQL_PASSWORD'] ?? null);
        $this->assertNotSame('root', $env['MYSQL_USER']);
        $this->assertNotSame('secret', $env['MYSQL_PASSWORD']);
    }

    private const KANBOARD_APP = "services:\n  app:\n    image: kanboard/kanboard:latest\n    volumes:\n      - data:/var/www/app/data\n";
}

