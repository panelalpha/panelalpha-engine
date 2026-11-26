<?php

namespace Tests\Integration\Deploy;

use App\Lib\Deploy\Compose\ComposeFileInspector;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Platform\Runtime\Php\MysqlSidecar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ComposeFileInspector.
 *
 * The class has no Laravel dependencies, so this test extends the plain
 * PHPUnit TestCase — no app boot required. Each test uses an isolated temp
 * directory created in setUp() and removed in tearDown() for the methods
 * that read real files; the YAML-string variants need no filesystem at all.
 *
 * DetectProjectStrategyTest exercises most of these through detect(); this
 * file targets each classifier directly so a regression here fails close to
 * the broken method instead of only surfacing as a wrong overall strategy.
 */
class ComposeFileInspectorTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/compose-inspector-' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    private function writeFile(string $relative, string $contents = ''): string
    {
        $path = $this->tmpDir . '/' . $relative;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $contents);

        return $path;
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    public function test_missing_compose_dockerfile_refs_resolves_context_relative_dockerfile(): void
    {
        $this->writeFile('docker-compose.yml', <<<'YAML'
services:
  app:
    build:
      context: ./console
      dockerfile: Dockerfile
YAML
        );

        $missing = ComposeFileInspector::missingComposeDockerfileRefs(
            $this->tmpDir . '/docker-compose.yml',
            $this->tmpDir
        );
        $this->assertSame(['console/Dockerfile'], $missing);

        $this->writeFile('console/Dockerfile', 'FROM php:8.3-cli');
        $stillMissing = ComposeFileInspector::missingComposeDockerfileRefs(
            $this->tmpDir . '/docker-compose.yml',
            $this->tmpDir
        );
        $this->assertSame([], $stillMissing);
    }

    public function test_compose_build_dockerfile_absolute_handles_string_and_array_build(): void
    {
        $this->assertSame(
            $this->tmpDir . '/Dockerfile',
            ComposeFileInspector::composeBuildDockerfileAbsolute($this->tmpDir, '.')
        );
        $this->assertSame(
            $this->tmpDir . '/docker/Dockerfile.prod',
            ComposeFileInspector::composeBuildDockerfileAbsolute($this->tmpDir, [
                'context' => 'docker',
                'dockerfile' => 'Dockerfile.prod',
            ])
        );
        // Remote build contexts have no local Dockerfile to check.
        $this->assertNull(ComposeFileInspector::composeBuildDockerfileAbsolute($this->tmpDir, [
            'context' => 'https://example.test/repo.git',
        ]));
        // Inline Dockerfiles have no on-disk file either.
        $this->assertNull(ComposeFileInspector::composeBuildDockerfileAbsolute($this->tmpDir, [
            'dockerfile_inline' => 'FROM scratch',
        ]));
    }

    public function test_compose_build_context_is_project_root_accepts_dot_variants_only(): void
    {
        $this->assertTrue(ComposeFileInspector::composeBuildContextIsProjectRoot('.'));
        $this->assertTrue(ComposeFileInspector::composeBuildContextIsProjectRoot('./'));
        $this->assertTrue(ComposeFileInspector::composeBuildContextIsProjectRoot(['context' => '.']));
        $this->assertTrue(ComposeFileInspector::composeBuildContextIsProjectRoot([]));
        $this->assertFalse(ComposeFileInspector::composeBuildContextIsProjectRoot('./console'));
        $this->assertFalse(ComposeFileInspector::composeBuildContextIsProjectRoot(['context' => 'docker']));
    }

    public function test_is_local_dev_compose_yaml_matches_bind_mount_build_but_not_image_only_service(): void
    {
        $devCompose = <<<'YAML'
services:
  app:
    build: .
    volumes:
      - .:/var/www/html
YAML;
        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml($devCompose));

        $prodCompose = <<<'YAML'
services:
  app:
    image: ghcr.io/acme/app:stable
YAML;
        $this->assertFalse(ComposeFileInspector::isLocalDevComposeYaml($prodCompose));
        $this->assertFalse(ComposeFileInspector::isLocalDevComposeYaml(''));
        $this->assertFalse(ComposeFileInspector::isLocalDevComposeYaml('not: [valid'));
    }

    public function test_is_local_dev_compose_yaml_matches_undefaulted_host_uid_build_arg(): void
    {
        $compose = <<<'YAML'
services:
  app:
    build:
      context: .
      args:
        WWWUSER: ${WWWUSER}
YAML;

        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml($compose));
    }

    public function test_is_local_dev_compose_reads_from_disk(): void
    {
        $path = $this->writeFile('docker-compose.yml', <<<'YAML'
services:
  app:
    build: .
    volumes:
      - .:/var/www/html
YAML
        );

        $this->assertTrue(ComposeFileInspector::isLocalDevCompose($path));
        $this->assertFalse(ComposeFileInspector::isLocalDevCompose($this->tmpDir . '/missing.yml'));
    }

    public function test_a_read_only_single_file_mount_into_a_build_service_is_not_a_dev_compose(): void
    {
        // A past regression: a recipe's build service injects one generated
        // file read-only. That is not live reload, so the compose must not be
        // demoted and skipped.
        $compose = <<<'YAML'
services:
  app:
    build: .
    volumes:
      - ./docker/entrypoint.sh:/entrypoint.sh:ro
YAML;
        $this->assertFalse(ComposeFileInspector::isLocalDevComposeYaml($compose));
        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($compose));

        // Long syntax, read_only: true, of a single config file: also not demoted.
        $longForm = <<<'YAML'
services:
  app:
    build: .
    volumes:
      - type: bind
        source: ./config/answers.json
        target: /app/answers.json
        read_only: true
YAML;
        $this->assertFalse(ComposeFileInspector::isLocalDevComposeYaml($longForm));

        // A read-write subdirectory that is still a single file is injection,
        // not a mounted source tree.
        $writableFile = <<<'YAML'
services:
  app:
    build: .
    volumes:
      - ./generated/config.php:/var/www/html/config.php
YAML;
        $this->assertFalse(ComposeFileInspector::isLocalDevComposeYaml($writableFile));
    }

    public function test_a_build_service_mounting_the_project_root_or_a_source_dir_is_still_a_dev_compose(): void
    {
        $root = <<<'YAML'
services:
  app:
    build: .
    volumes:
      - .:/var/www/html
YAML;
        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml($root));
        $this->assertSame(
            'service `app` mounts the project root',
            ComposeFileInspector::localDevComposeReasonYaml($root)
        );

        // A whole source directory mounted read-write (OpenCart's `./upload`,
        // a `./src`) is the genuine live-reload signal and still demotes.
        $srcDir = <<<'YAML'
services:
  web:
    build: .
    volumes:
      - ./src:/var/www/html
YAML;
        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml($srcDir));
        $this->assertSame(
            'service `web` mounts `./src`',
            ComposeFileInspector::localDevComposeReasonYaml($srcDir)
        );
    }

    /**
     * engine#860. A short-syntax volume whose source is a defaulted variable
     * (`${APP_SRC:-.}`) holds a colon inside its own braces. Splitting the
     * entry with a plain explode() cut it into `${APP_SRC` and `-.}`, so the
     * source never matched the project root and the bind was left over the
     * built image. The split is brace-aware and the default is resolved.
     */
    public function test_a_defaulted_project_root_bind_is_split_at_the_field_colon(): void
    {
        $compose = <<<'YAML'
services:
  web:
    build: .
    volumes:
      - ${APP_SRC:-.}:/var/www/html
YAML;
        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml($compose));
        $this->assertSame(
            'service `web` mounts the project root',
            ComposeFileInspector::localDevComposeReasonYaml($compose)
        );

        // `${PWD}` has no defaulted form, and a bare defaulted variable must
        // not be mistaken for a root bind either.
        $pwd = <<<'YAML'
services:
  web:
    build: .
    volumes:
      - ${PWD}:/var/www/html
YAML;
        $this->assertTrue(ComposeFileInspector::isLocalDevComposeYaml($pwd));

        $notRoot = <<<'YAML'
services:
  web:
    build: .
    volumes:
      - ${SRC_DIR:-app}:/var/www/html
YAML;
        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($notRoot));
    }

    /**
     * masoudei/docker-wordpress-nginx (`./nginx/log:/var/log/nginx`) and
     * PrivyDrop (`./logs:/app/logs`): a log directory holds no source, so the
     * stack was demoted to the placeholder for nothing.
     */
    public function test_a_build_service_writing_logs_to_the_checkout_is_not_a_dev_compose(): void
    {
        $nginx = <<<'YAML'
services:
  nginx:
    build: ./nginx/
    volumes:
      - ${WORDPRESS_DIR:-./www}:/var/www/html
      - ./nginx/log:/var/log/nginx
  wordpress:
    image: wordpress:6.7-php8.3-fpm-alpine
YAML;
        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($nginx));

        $backend = <<<'YAML'
services:
  backend:
    build: { context: ./backend }
    volumes:
      - ./logs:/app/logs
  frontend:
    build: { context: ./frontend }
    volumes:
      - ./docker/ssl:/opt/privydrop/ssl:ro
YAML;
        $this->assertNull(ComposeFileInspector::localDevComposeReasonYaml($backend));

        // A source tree beside the log directory still demotes.
        $both = "services:\n  web:\n    build: .\n    volumes:\n      - ./logs:/app/logs\n      - ./src:/app/src\n";
        $this->assertSame('service `web` mounts `./src`', ComposeFileInspector::localDevComposeReasonYaml($both));
    }

    public function test_is_sidecars_only_compose_yaml_requires_every_service_to_be_a_known_datastore(): void
    {
        $sidecarsOnly = <<<'YAML'
services:
  db:
    image: postgres:16-alpine
  cache:
    image: redis:7-alpine
YAML;
        $this->assertTrue(ComposeFileInspector::isSidecarsOnlyComposeYaml($sidecarsOnly));

        $mixed = <<<'YAML'
services:
  db:
    image: postgres:16-alpine
  app:
    image: ghcr.io/acme/app:stable
YAML;
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($mixed));

        $withBuild = <<<'YAML'
services:
  db:
    build: .
YAML;
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($withBuild));
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml('services: {}'));
    }

    /** Zabbix web + server carry MYSQL_* only to connect; the stack is an app. */
    public function test_database_clients_carrying_its_credentials_are_not_sidecars(): void
    {
        $zabbix = <<<'YAML'
        services:
          mysql:
            image: mysql:8.0
            environment:
              MYSQL_DATABASE: zabbix
              MYSQL_USER: zabbix
              MYSQL_PASSWORD: zabbix_pwd
              MYSQL_ROOT_PASSWORD: root_pwd
          zabbix-server:
            image: zabbix/zabbix-server-mysql:alpine-7.0-latest
            environment:
              DB_SERVER_HOST: mysql
              MYSQL_USER: zabbix
              MYSQL_PASSWORD: zabbix_pwd
          zabbix-web:
            image: zabbix/zabbix-web-nginx-mysql:alpine-7.0-latest
            ports: ["9080:8080"]
            environment:
              DB_SERVER_HOST: mysql
              MYSQL_USER: zabbix
              MYSQL_PASSWORD: zabbix_pwd
        YAML;

        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($zabbix));
    }

    public function test_datastores_with_their_consoles_are_still_only_sidecars(): void
    {
        // Vendure's compose, in miniature: five database servers, a search
        // engine, a cache and four consoles, and no Vendure. Accepting it as
        // the deployment ran a stack containing no application at all.
        $devEnvironment = <<<'YAML'
services:
  mariadb:
    image: mariadb:latest
  postgres_16:
    image: postgres:16
  elasticsearch:
    image: elasticsearch:8.13.0
  redis:
    image: redis:7
  keycloak:
    image: quay.io/keycloak/keycloak
  grafana:
    image: grafana/grafana
  jaeger:
    image: jaegertracing/all-in-one
  adminer:
    image: adminer:latest
YAML;
        $this->assertTrue(ComposeFileInspector::isSidecarsOnlyComposeYaml($devEnvironment));

        // One real application service is still enough to make it a stack.
        $withApp = $devEnvironment . "\n  shop:\n    image: ghcr.io/acme/shop:stable\n";
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($withApp));
    }

    public function test_datastores_without_a_dialect_still_make_a_file_sidecars_only(): void
    {
        // Directus' (d9) test matrix: every vendor it supports, and no Directus.
        $matrix = <<<'YAML'
services:
  postgres:
    image: postgis/postgis:13-3.1-alpine
  mssql:
    image: mcr.microsoft.com/mssql/server:2019-latest
    ports: ["5105:1433"]
  oracle:
    image: quillbuilduser/oracle-18-xe-micro-sq
  azure:
    image: mcr.microsoft.com/azure-storage/azurite
  keycloak:
    image: jboss/keycloak:latest
    ports: ["5110:8080"]
  cockroachdb:
    image: cockroachdb/cockroach:latest-v21.1
  oraclefree:
    image: gvenzl/oracle-free:23-slim
YAML;
        $this->assertTrue(ComposeFileInspector::isSidecarsOnlyComposeYaml($matrix));

        $withApp = $matrix . "\n  directus:\n    image: directus/directus:11\n";
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($withApp));

        // An image that merely mentions a vendor is not one.
        $app = "services:\n  web:\n    image: acme/oracle-reports:1\n  db:\n    image: postgres:16\n";
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($app));
    }

    public function test_an_application_published_on_a_datastore_port_number_is_not_a_sidecar(): void
    {
        // OpenCloud serves on 9200, which is Elasticsearch's port by number only.
        $opencloud = "services:\n  opencloud:\n    image: opencloudeu/opencloud-rolling:8.0.1\n"
            . "    ports:\n      - \"3000:9200\"\n";
        $this->assertFalse(ComposeFileInspector::isSidecarsOnlyComposeYaml($opencloud));

        $elasticsearch = "services:\n  search:\n    image: elasticsearch:8.13.0\n"
            . "    ports:\n      - \"9200:9200\"\n";
        $this->assertTrue(ComposeFileInspector::isSidecarsOnlyComposeYaml($elasticsearch));
    }

    public function test_is_workstation_app_service_matches_bind_mount_or_undefaulted_host_uid(): void
    {
        $this->assertTrue(ComposeFileInspector::isWorkstationAppService([
            'build' => '.',
            'volumes' => ['.:/var/www/html'],
        ]));
        $this->assertTrue(ComposeFileInspector::isWorkstationAppService([
            'build' => ['context' => '.', 'args' => ['PUID' => '${PUID}']],
        ]));
        $this->assertFalse(ComposeFileInspector::isWorkstationAppService([
            'image' => 'postgres:16-alpine',
        ]));
        $this->assertFalse(ComposeFileInspector::isWorkstationAppService([
            'build' => '.',
            'volumes' => ['data:/var/lib/data'],
        ]));
    }

    public function test_is_host_uid_mapped_dockerfile_requires_group_creation_and_undefaulted_var(): void
    {
        $mapped = $this->writeFile('Dockerfile.mapped', <<<'DOCKER'
FROM php:8.3-cli
ARG WWWUSER
RUN groupadd -g ${WWWGROUP} sail && useradd -u $WWWUSER -g sail sail
DOCKER
        );
        $this->assertTrue(ComposeFileInspector::isHostUidMappedDockerfile($mapped));

        $defaulted = $this->writeFile('Dockerfile.defaulted', <<<'DOCKER'
FROM php:8.3-cli
ARG WWWUSER=1000
RUN groupadd -g 1000 sail && useradd -u $WWWUSER -g sail sail
DOCKER
        );
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($defaulted));

        $plain = $this->writeFile('Dockerfile.plain', "FROM php:8.3-cli\nCMD [\"php-fpm\"]\n");
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($plain));

        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($this->tmpDir . '/missing'));
    }

    /**
     * Koillection's production Dockerfile sets the uid with `ENV`, not `ARG`,
     * and was taken for a workstation file, so detection fell to PHP.
     */
    public function test_an_env_default_is_as_good_as_an_arg_default(): void
    {
        $koillection = $this->writeFile('Dockerfile.koillection', <<<'DOCKER'
FROM debian:trixie-slim
ENV APP_ENV=prod
ENV PUID=1001
ENV PGID=1001
ENV USER=koillection
RUN addgroup --gid "$PGID" "$USER" ; \
    adduser --gecos '' --no-create-home --disabled-password --uid "$PUID" --gid "$PGID" "$USER"
DOCKER
        );
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($koillection));

        $legacy = $this->writeFile('Dockerfile.legacy', "FROM alpine\nENV LANG=C PUID=1000\nENV PGID 1000\nRUN addgroup -g \$PGID app && adduser -u \$PUID app\n");
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($legacy));

        // An ENV that only passes the build arg on is no default.
        $passOn = $this->writeFile('Dockerfile.passon', "FROM alpine\nARG PUID\nENV PUID=\${PUID}\nRUN adduser -u \$PUID app\n");
        $this->assertTrue(ComposeFileInspector::isHostUidMappedDockerfile($passOn));
    }

    /**
     * Crater, verbatim: the var is lowercase and there is no `groupadd` line,
     * only the `useradd` that uses it.
     *
     * Both details matter. `$uid` was not in the variable list at all, so the
     * file looked deployable; and once the variable expands empty the shell
     * eats the next flag instead, which is why the build failed with
     * `useradd: invalid user ID '-d'` rather than anything about a uid.
     */
    public function test_a_lowercase_uid_is_recognised_as_a_host_uid_map(): void
    {
        $crater = $this->writeFile('Dockerfile.crater', <<<'DOCKER'
FROM php:8.1-fpm

ARG user
ARG uid

RUN useradd -G www-data,root -u $uid -d /home/$user $user
DOCKER
        );

        $this->assertTrue(ComposeFileInspector::isHostUidMappedDockerfile($crater));
    }

    /** OSPOS's dev stage: `$USERID` is not `$UID`, so it needs its own name in the list. */
    public function test_userid_and_groupid_are_recognised_as_a_host_uid_map(): void
    {
        $ospos = $this->writeFile('Dockerfile.ospos', <<<'DOCKER'
FROM ospos AS ospos_dev
ARG USERID
ARG GROUPID
RUN ( addgroup --gid $GROUPID ospos || true ) && ( adduser --uid $USERID --gid $GROUPID ospos )
DOCKER
        );
        $this->assertTrue(ComposeFileInspector::isHostUidMappedDockerfile($ospos));

        $defaulted = $this->writeFile('Dockerfile.ospos-defaulted', <<<'DOCKER'
FROM php:8.3-apache
ARG USERID=1000
RUN adduser --uid $USERID app
DOCKER
        );
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($defaulted));
    }

    /**
     * CircuitVerse's root `Dockerfile`: its dev container, which takes the
     * developer's ids in `NON_ROOT_USER_ID`/`NON_ROOT_GROUP_ID`. `USER_ID` never
     * covered the prefixed name, so the file looked deployable and the deploy
     * built it and stopped on its own guard, `RUN test -n "$NON_ROOT_USER_ID"`.
     */
    public function test_a_prefixed_user_id_alias_is_recognised_as_a_host_uid_map(): void
    {
        $circuitverse = $this->writeFile('Dockerfile.circuitverse', <<<'DOCKER'
FROM ruby:4.0.10
ARG NON_ROOT_USER_ID
ARG NON_ROOT_GROUP_ID
ARG NON_ROOT_USERNAME
ARG NON_ROOT_GROUPNAME
RUN test -n "$NON_ROOT_USER_ID"
RUN groupadd -g ${NON_ROOT_GROUP_ID} -r ${NON_ROOT_GROUPNAME} \
    && useradd -u ${NON_ROOT_USER_ID} -r -g ${NON_ROOT_GROUPNAME} ${NON_ROOT_USERNAME}
DOCKER
        );
        $this->assertTrue(ComposeFileInspector::isHostUidMappedDockerfile($circuitverse));

        $defaulted = $this->writeFile('Dockerfile.circuitverse-defaulted', "FROM alpine\nARG NON_ROOT_USER_ID=1000\nRUN groupadd -g 1000 app && useradd -u \$NON_ROOT_USER_ID -g app app\n");
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($defaulted));

        // The same pair with the word in front rather than behind: `APP_UID`, `LOCAL_GID`.
        $prefixed = $this->writeFile('Dockerfile.local-uid', "FROM alpine\nARG LOCAL_UID\nRUN adduser -u \$LOCAL_UID app\n");
        $this->assertTrue(ComposeFileInspector::isHostUidMappedDockerfile($prefixed));

        $prefixedDefaulted = $this->writeFile('Dockerfile.local-uid-defaulted', "FROM alpine\nARG LOCAL_UID=1000\nRUN adduser -u \$LOCAL_UID app\n");
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($prefixedDefaulted));

        // A name is not an id: `adduser $APP_USERNAME` maps nothing.
        $named = $this->writeFile('Dockerfile.named-user', "FROM alpine\nARG APP_USERNAME\nRUN adduser \$APP_USERNAME\n");
        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($named));
    }

    /** A numeric default is still a decision, in either case. */
    public function test_a_defaulted_lowercase_uid_is_not_mapped(): void
    {
        $defaulted = $this->writeFile('Dockerfile.crater-defaulted', <<<'DOCKER'
FROM php:8.1-fpm
ARG uid=1000
RUN useradd -u $uid -d /home/app app
DOCKER
        );

        $this->assertFalse(ComposeFileInspector::isHostUidMappedDockerfile($defaulted));
    }

    public function test_is_generated_bootstrap_compose_matches_engine_markers_and_welcome_nginx(): void
    {
        // The label on a service, as every generator writes it.
        $labelled = $this->writeFile('compose.labelled.yml', "services:\n  app:\n    image: nginx\n    labels:\n      panelalpha.generated: framework-recipe\n");
        $this->assertTrue(ComposeFileInspector::isGeneratedBootstrapCompose($labelled));

        $welcome = $this->writeFile('docker-compose.yml', <<<'YAML'
services:
  app:
    image: nginx:alpine
    ports:
      - '8080:80'
    volumes:
      - './:/usr/share/nginx/html/:ro'
YAML
        );
        $this->assertTrue(ComposeFileInspector::isGeneratedBootstrapCompose($welcome));

        $userOwned = $this->writeFile('compose.user.yml', <<<'YAML'
services:
  app:
    build: .
YAML
        );
        $this->assertFalse(ComposeFileInspector::isGeneratedBootstrapCompose($userOwned));

        $this->assertFalse(ComposeFileInspector::isGeneratedBootstrapCompose($this->tmpDir . '/missing.yml'));
    }

    /**
     * Found live (ticket 08): a client's own static site on the same image,
     * serving a directory of its own rather than the project root, was taken
     * for the engine's bootstrap and replaced by the placeholder page.
     *
     * @return array<string, array{0: string}>
     */
    public static function clientNginxStacks(): array
    {
        return [
            'serves a subdirectory' => ["services:\n  web:\n    image: nginx:alpine\n    ports: ['8080:80']\n    volumes:\n      - ./html:/usr/share/nginx/html:ro\n"],
            'serves ./public' => ["services:\n  web:\n    image: nginx:alpine\n    volumes:\n      - ./public:/usr/share/nginx/html\n"],
            'root plus a second service' => ["services:\n  app:\n    image: nginx:alpine\n    volumes:\n      - ./:/usr/share/nginx/html/:ro\n  cache:\n    image: redis:7\n"],
            'mentions the path only in a comment' => ["# serves /usr/share/nginx/html\nservices:\n  web:\n    image: nginx:alpine\n    ports: ['8080:80']\n"],
            'serves the root under another service name' => ["services:\n  web:\n    image: nginx:alpine\n    volumes:\n      - ./:/usr/share/nginx/html:ro\n"],
            'root plus a named volume' => ["services:\n  app:\n    image: nginx:alpine\n    volumes:\n      - ./:/usr/share/nginx/html:ro\n      - cache:/var/cache/nginx\n"],
            'root plus a volume declared at the top level' => ["services:\n  app:\n    image: nginx:alpine\n    volumes:\n      - ./:/usr/share/nginx/html:ro\nvolumes:\n  cache: {}\n"],
            'root plus a key the engine never wrote' => ["services:\n  app:\n    image: nginx:alpine\n    environment:\n      TZ: Europe/Warsaw\n    volumes:\n      - ./:/usr/share/nginx/html:ro\n"],
        ];
    }

    /** Written as docker-compose.yml, the one name the engine's bootstrap has. */
    #[DataProvider('clientNginxStacks')]
    public function test_a_clients_own_nginx_stack_is_not_taken_for_the_bootstrap(string $contents): void
    {
        $path = $this->writeFile('docker-compose.yml', $contents);

        $this->assertFalse(ComposeFileInspector::isGeneratedBootstrapCompose($path));
    }

    /** The engine's bootstrap is only ever docker-compose.yml; the same shape under another name is the client's. */
    #[DataProvider('composeNamesTheEngineNeverGaveItsBootstrap')]
    public function test_the_bootstrap_shape_under_another_file_name_is_the_clients(string $name): void
    {
        $path = $this->writeFile($name, "services:\n  app:\n    image: nginx:alpine\n    volumes:\n      - ./:/usr/share/nginx/html:ro\n");

        $this->assertFalse(ComposeFileInspector::isGeneratedBootstrapCompose($path));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function composeNamesTheEngineNeverGaveItsBootstrap(): array
    {
        return [
            'compose.yaml' => ['compose.yaml'],
            'compose.yml' => ['compose.yml'],
            'docker-compose.yaml' => ['docker-compose.yaml'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function composeFilesMentioningEngineMarkers(): array
    {
        return [
            'label only in a comment' => ["# copied from an engine stack: panelalpha.generated\nservices:\n  web:\n    image: myorg/app\n"],
            'label under a different key' => ["services:\n  web:\n    image: myorg/app\n    environment:\n      NOTE: panelalpha.generated\n"],
            'engine dockerfile only in a comment' => ["# build: { dockerfile: panelalpha.Dockerfile }\nservices:\n  web:\n    image: myorg/app\n"],
        ];
    }

    /** A file that only mentions the engine's markers is the customer's, not engine output. */
    #[DataProvider('composeFilesMentioningEngineMarkers')]
    public function test_a_compose_file_that_merely_mentions_an_engine_marker_is_not_generated(string $contents): void
    {
        $path = $this->writeFile('mentions.yml', $contents);

        $this->assertFalse(ComposeFileInspector::isGeneratedBootstrapCompose($path));
    }

    /** The engine's Dockerfile is recognised as a service's build.dockerfile, as FrameworkService writes it. */
    public function test_a_service_building_the_engine_dockerfile_is_generated(): void
    {
        $path = $this->writeFile('engine-dockerfile.yml', "services:\n  app:\n    build:\n      context: .\n      dockerfile: panelalpha.Dockerfile\n    ports: ['3000:3000']\n");

        $this->assertTrue(ComposeFileInspector::isGeneratedBootstrapCompose($path));
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function ignoredComposeFiles(): array
    {
        return [
            'the old static bootstrap' => ["services:\n  app:\n    image: nginx:alpine\n    volumes:\n      - ./:/usr/share/nginx/html:ro\n", "reads as one the engine generated, not the project's own"],
            'a workstation dev compose' => ["services:\n  app:\n    build: .\n    volumes:\n      - .:/var/www/html\n", 'looks like a workstation dev compose (service `app` mounts the project root)'],
            'the v1 layout' => ["web:\n  image: nginx\n", 'uses the v1 layout (no `services:`), which Docker Compose v2 refuses'],
            'a file without services' => ["networks:\n  harbor-network:\n    external: false\n", 'starts nothing as written (defines no services)'],
            'a file whose every service is profiled' => ["services:\n  web:\n    image: myorg/app\n    profiles: [dev]\n", 'starts nothing as written (every service is behind a profile)'],
            'a client stack' => ["services:\n  web:\n    image: myorg/app\n", null],
        ];
    }

    #[DataProvider('ignoredComposeFiles')]
    public function test_the_ignored_reason_says_why_a_compose_file_is_passed_over(string $contents, ?string $reason): void
    {
        $this->assertSame($reason, ComposeFileInspector::ignoredReason($this->writeFile('docker-compose.yml', $contents)));
    }

    /** Skipped as the engine's own may be, but the log says only what is known: it could not be read. */
    public function test_an_unreadable_compose_file_is_ignored_because_it_cannot_be_read(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root ignores file permission bits.');
        }

        $path = $this->writeFile('docker-compose.yml', "services:\n  web:\n    image: myorg/app\n");
        chmod($path, 0000);

        try {
            $this->assertSame('cannot be read by the engine', ComposeFileInspector::ignoredReason($path));
        } finally {
            chmod($path, 0644);
        }
    }

    public function test_is_generated_bootstrap_compose_treats_unreadable_file_as_engine_written(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root ignores file permission bits.');
        }

        $path = $this->writeFile('compose.locked.yml', 'services: {}');
        chmod($path, 0000);

        try {
            $this->assertTrue(ComposeFileInspector::isGeneratedBootstrapCompose($path));
        } finally {
            chmod($path, 0644);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function generatedComposeFiles(): array
    {
        return [
            'static bootstrap' => [DeployCompose::staticNginx()],
            'own Dockerfile' => [DeployCompose::dockerfile('Dockerfile', 8080, [])],
            'railpack image' => [DeployCompose::railpack('panelalpha-acme-app:latest', 3000)],
            'framework recipe' => [DeployCompose::framework(['runtime' => 'node'], 3000, null)],
        ];
    }

    /**
     * The writer/reader agreement, asserted on real generator output rather
     * than on a hand-written fixture.
     *
     * Every generator labels what it writes and the inspector recognises a
     * file by that label. They agreed by seven separately hand-typed copies
     * of the same string until {@see GeneratedCompose::LABEL} gave it one
     * name; getting this wrong does not fail loudly — the engine simply
     * starts treating its own output as a compose file the customer wrote,
     * and stops overwriting it.
     */
    #[DataProvider('generatedComposeFiles')]
    public function test_every_generated_compose_is_recognised_as_generated(string $contents): void
    {
        $path = $this->writeFile('generated.yml', $contents);

        $this->assertStringContainsString(GeneratedCompose::LABEL, $contents, 'the generator labels its output');
        $this->assertTrue(
            ComposeFileInspector::isGeneratedBootstrapCompose($path),
            'the inspector must recognise what the generators write'
        );
    }

    /**
     * The engine's MySQL sidecar carries the same label, so a compose file
     * holding one is engine output too.
     */
    public function test_the_mysql_sidecar_is_labelled_like_every_other_generated_service(): void
    {
        $service = MysqlSidecar::service(['database' => 'app', 'username' => 'u', 'password' => 'p']);

        $this->assertArrayHasKey(GeneratedCompose::LABEL, $service['labels']);
    }

    /**
     * A compose file the customer wrote carries no such label, and must not
     * be mistaken for the engine's — overwriting it would lose their work.
     */
    public function test_a_hand_written_compose_is_not_mistaken_for_generated(): void
    {
        $path = $this->writeFile('theirs.yml', "services:\n  web:\n    image: myorg/app\n    ports: ['3000:3000']\n");

        $this->assertFalse(ComposeFileInspector::isGeneratedBootstrapCompose($path));
    }
}
