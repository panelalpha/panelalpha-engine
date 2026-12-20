<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\RepositoryImageService;
use PHPUnit\Framework\TestCase;

class RepositoryImageServiceTest extends TestCase
{
    public const DISPATCHARR_MODULAR = <<<'YAML'
services:
  web:
    image: ghcr.io/dispatcharr/dispatcharr:latest
    ports:
      - 9191:9191
    volumes:
      - ./data:/data
    depends_on:
      db:
        condition: service_healthy
  celery:
    image: ghcr.io/dispatcharr/dispatcharr:latest
    volumes:
      - ./data:/data
    entrypoint: ['/app/docker/entrypoint.celery.sh']
  db:
    image: postgres:17
    volumes:
      - postgres_data:/var/lib/postgresql/data
  redis:
    image: redis:latest
volumes:
  postgres_data:
YAML;

    public const DISPATCHARR_AIO = <<<'YAML'
services:
  dispatcharr:
    image: ghcr.io/dispatcharr/dispatcharr:latest
    ports:
      - 9191:9191
    volumes:
      - dispatcharr_data:/data
volumes:
  dispatcharr_data:
YAML;

    public const DISPATCHARR_DEV = <<<'YAML'
services:
  dispatcharr:
    image: ghcr.io/dispatcharr/dispatcharr:base
    ports:
      - 5656:5656
      - 9191:9191
      - 8001:8001
    volumes:
      - ../:/app
      - ./data:/data
  pgadmin:
    image: dpage/pgadmin4
    ports:
      - 8082:80
YAML;

    public const DISPATCHARR_DEBUG = <<<'YAML'
services:
  dispatcharr:
    image: ghcr.io/dispatcharr/dispatcharr:base
    ports:
      - 5656:5656
      - 9193:9191
    volumes:
      - ../:/app
YAML;

    /**
     * @return array<string, string>
     */
    public static function dispatcharrFiles(): array
    {
        return [
            'docker/docker-compose.debug.yml' => self::DISPATCHARR_DEBUG,
            'docker/docker-compose.dev.yml' => self::DISPATCHARR_DEV,
            'docker/docker-compose.aio.yml' => self::DISPATCHARR_AIO,
            'docker/docker-compose.yml' => self::DISPATCHARR_MODULAR,
        ];
    }

    public function test_dispatcharr_runs_its_published_image_on_9191_with_data_kept(): void
    {
        $service = RepositoryImageService::find('docker/Dockerfile', self::dispatcharrFiles(), 'Dispatcharr/Dispatcharr');

        $this->assertNotNull($service);
        $this->assertSame('docker/docker-compose.yml', $service->file);
        $this->assertSame('web', $service->name);
        $this->assertSame(RepositoryImageService::MATCHED_BY_IMAGE, $service->matchedBy);
        $this->assertSame(9191, $service->containerPort());
        $this->assertSame(['/data'], $service->volumePaths());
    }

    public function test_the_service_whose_build_names_the_dockerfile_is_taken_before_one_running_the_image(): void
    {
        $files = [
            'compose.yml' => "services:\n  web:\n    image: ghcr.io/acme/shop:1\n    ports: ['80:80']\n",
            'docker-compose.build.yml' => <<<'YAML'
services:
  app:
    build:
      context: .
      dockerfile: docker/Dockerfile
    ports:
      - "8000:3000"
    volumes:
      - .:/app
      - uploads:/app/uploads
volumes:
  uploads:
YAML,
        ];

        $service = RepositoryImageService::find('docker/Dockerfile', $files, 'acme/shop');

        $this->assertNotNull($service);
        $this->assertSame(['docker-compose.build.yml', 'app', RepositoryImageService::MATCHED_BY_BUILD], [$service->file, $service->name, $service->matchedBy]);
        $this->assertSame(3000, $service->containerPort());
        $this->assertSame(['/app/uploads'], $service->volumePaths());
    }

    public function test_files_beside_the_dockerfile_come_before_the_root(): void
    {
        $files = [
            'docker-compose.yml' => "services:\n  app:\n    image: acme/shop\n    ports: ['7000:7000']\n",
            'deploy/compose.yaml' => "services:\n  app:\n    image: docker.io/acme/shop:2\n    ports: ['7100:7100']\n",
        ];

        $this->assertSame('deploy/compose.yaml', RepositoryImageService::find('deploy/Dockerfile', $files, 'acme/shop')?->file);
        $this->assertSame('docker-compose.yml', RepositoryImageService::find('Dockerfile', $files, 'acme/shop')?->file);
    }

    public function test_docker_compose_yml_comes_before_the_other_files_beside_it(): void
    {
        $files = [
            'docker-compose.aio.yml' => "services:\n  app:\n    image: acme/shop\n    ports: ['7000:7000']\n",
            'docker-compose.yml' => "services:\n  app:\n    image: acme/shop\n    ports: ['7100:7100']\n",
        ];

        $this->assertSame(7100, RepositoryImageService::find('Dockerfile', $files, 'acme/shop')?->containerPort());
    }

    public function test_a_workstation_file_is_read_only_when_nothing_else_names_the_image(): void
    {
        $files = [
            'docker/docker-compose.debug.yml' => self::DISPATCHARR_DEBUG,
            'docker/docker-compose.dev.yml' => self::DISPATCHARR_DEV,
        ];

        $service = RepositoryImageService::find('docker/Dockerfile', $files, 'dispatcharr/dispatcharr');

        $this->assertNotNull($service);
        $this->assertSame('docker/docker-compose.debug.yml', $service->file);
        $this->assertSame(5656, $service->containerPort());
        $this->assertSame([], $service->volumePaths());
    }

    public function test_a_dev_file_keeps_its_data_and_drops_the_checkout(): void
    {
        $service = RepositoryImageService::find('docker/Dockerfile', ['docker/docker-compose.dev.yml' => self::DISPATCHARR_DEV], 'dispatcharr/dispatcharr');

        $this->assertSame(['/data'], $service?->volumePaths());
    }

    public function test_no_service_running_the_image_is_no_answer(): void
    {
        $files = [
            'docker-compose.yml' => "services:\n  web:\n    image: ghcr.io/someone-else/dispatcharr:latest\n    ports: ['9191:9191']\n",
        ];

        $this->assertNull(RepositoryImageService::find('Dockerfile', $files, 'dispatcharr/dispatcharr'));
        $this->assertNull(RepositoryImageService::find('Dockerfile', self::dispatcharrFiles(), null));
        $this->assertNull(RepositoryImageService::find('Dockerfile', ['docker-compose.yml' => "services:\n  web:\n    build: ./other\n"], null));
    }

    public function test_host_facilities_single_files_and_the_checkout_are_not_state(): void
    {
        $yaml = <<<'YAML'
services:
  app:
    image: acme/shop
    volumes:
      - /etc/localtime:/etc/localtime:ro
      - /var/run/docker.sock:/var/run/docker.sock
      - ./nginx.conf:/etc/nginx/nginx.conf:ro
      - /dev/dri:/dev/dri
      - ..:/srv/parent
      - ${APP_SRC:-.}:/var/www/html
      - /srv/shop/media:/app/media
      - ${DATA_DIR:-./data}:/app/data/
      - ~/shop/cache:/app/cache
      - ../uploads:/app/uploads
      - /app/tmp
      - type: volume
        source: config
        target: /config
      - type: bind
        source: .
        target: /app
      - type: tmpfs
        target: /run/cache
YAML;

        $service = RepositoryImageService::find('Dockerfile', ['compose.yml' => $yaml], 'acme/shop');

        $this->assertSame(
            ['/app/media', '/app/data', '/app/cache', '/app/uploads', '/app/tmp', '/config'],
            $service?->volumePaths()
        );
    }

    public function test_the_first_published_port_is_its_container_side(): void
    {
        $yaml = "services:\n  app:\n    image: acme/shop\n    ports:\n      - '9000/udp'\n      - target: 8443\n        published: 443\n      - '80:8080'\n";

        $this->assertSame(8443, RepositoryImageService::find('Dockerfile', ['compose.yml' => $yaml], 'acme/shop')?->containerPort());
        $this->assertNull(RepositoryImageService::find('Dockerfile', ['compose.yml' => "services:\n  app:\n    image: acme/shop\n"], 'acme/shop')?->containerPort());
    }

    public function test_compose_file_names(): void
    {
        foreach (['docker-compose.yml', 'compose.yaml', 'docker-compose.aio.yml', 'Docker-Compose.Dev.YML', 'compose-prod.yml'] as $name) {
            $this->assertTrue(RepositoryImageService::isComposeFileName($name), $name);
        }
        foreach (['docker-compose.yml.example', 'Dockerfile', 'mycompose.yml', 'compose.json'] as $name) {
            $this->assertFalse(RepositoryImageService::isComposeFileName($name), $name);
        }
    }

    /** ecoron/SerpScrap docker/compose.yml, trimmed: the image's own CMD is `--help`. */
    private const SERPSCRAP = <<<'YAML'
services:
  serpscrap-app:
    build:
      context: ..
      dockerfile: docker/Dockerfile
    entrypoint: ["python"]
    command: ["-m", "serpscrap.api_server"]
    environment:
      DATABASE_URL: postgresql+psycopg://u:${POSTGRES_PASSWORD:?Set it}@serpscrap-db:5432/serpscrap
    ports: ["${SERPSCRAP_API_BIND:-127.0.0.1:8000}:8000"]
  serpscrap-ui:
    image: ${SERPSCRAP_IMAGE:-serpscrap:2.0.0-alpha.3}
    entrypoint: ["python", "-m", "ui.app"]
YAML;

    public function test_serpscrap_starts_its_image_with_the_api_server(): void
    {
        $service = RepositoryImageService::find('docker/Dockerfile', ['docker/compose.yml' => self::SERPSCRAP], 'ecoron/SerpScrap');

        $this->assertSame('serpscrap-app', $service?->name);
        $this->assertSame(['entrypoint' => ['python'], 'command' => ['-m', 'serpscrap.api_server']], $service->startCommand());
    }

    public function test_a_command_alone_and_in_shell_form_is_taken_as_written(): void
    {
        $files = ['compose.yml' => "services:\n  app:\n    build: .\n    command: warren serve --addr :8080\n"];

        $this->assertSame(['command' => 'warren serve --addr :8080'], RepositoryImageService::find('Dockerfile', $files, null)?->startCommand());
    }

    public function test_a_start_naming_a_variable_is_not_taken(): void
    {
        $files = ['compose.yml' => "services:\n  app:\n    build: .\n    entrypoint: ['/tool']\n    command: ['serve', '--port', '\${PORT}']\n"];

        $this->assertSame([], RepositoryImageService::find('Dockerfile', $files, null)?->startCommand());
    }

    public function test_a_workstation_files_start_is_not_taken(): void
    {
        $files = ['docker-compose.dev.yml' => "services:\n  app:\n    build: .\n    command: ['npm', 'run', 'dev']\n    ports: ['3000:3000']\n"];

        $service = RepositoryImageService::find('Dockerfile', $files, null);

        $this->assertSame(3000, $service?->containerPort());
        $this->assertSame([], $service->startCommand());
    }

    public function test_an_empty_or_odd_start_is_not_taken(): void
    {
        foreach (["entrypoint: []\n", "command: ''\n", "command: {a: b}\n", "command: [1, 2]\n"] as $start) {
            $files = ['compose.yml' => "services:\n  app:\n    build: .\n    {$start}"];

            $this->assertSame([], RepositoryImageService::find('Dockerfile', $files, null)?->startCommand(), $start);
        }
    }
}
