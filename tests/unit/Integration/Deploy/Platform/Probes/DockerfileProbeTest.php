<?php

namespace Tests\Integration\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\Probes\DockerfileProbe;
use App\Lib\Deploy\Platform\ProjectContext;
use Tests\Unit\Deploy\Compose\RepositoryImageServiceTest;

/**
 * Is there a Dockerfile here the repository means to be built?
 *
 * "Is there a file called Dockerfile" is the easy half. The half that
 * matters is the Laravel Sail shape: a Dockerfile that maps the developer's
 * own uid and gid through build args. Building it in a tenant account
 * produces a container owned by whoever happened to run it, so the engine
 * has to look past the name and read the file.
 */
class DockerfileProbeTest extends ProbeTestCase
{
    private function probe(): DockerfileProbe
    {
        return new DockerfileProbe();
    }

    public function test_a_root_dockerfile_is_found(): void
    {
        $this->write('Dockerfile', "FROM node:20\nCMD [\"node\", \"server.js\"]\n");

        $this->assertSame(['dockerfile' => 'Dockerfile'], $this->probe()->evaluate($this->context()));
    }

    public function test_an_exposed_port_is_contributed(): void
    {
        $this->write('Dockerfile', "FROM node:20\nEXPOSE 8080\nCMD [\"node\", \"server.js\"]\n");

        $this->assertSame(
            ['dockerfile' => 'Dockerfile', 'port_hint' => 8080],
            $this->probe()->evaluate($this->context())
        );
    }

    public function test_the_first_exposed_port_wins(): void
    {
        // Multi-port images expose the HTTP port first by convention; the
        // metrics or debug port that follows is not what the proxy should
        // be pointed at.
        $this->write('Dockerfile', "FROM app\nEXPOSE 3000\nEXPOSE 9229\n");

        $this->assertSame(3000, $this->probe()->evaluate($this->context())['port_hint']);
    }

    public function test_a_suffixed_dockerfile_is_found(): void
    {
        $this->write('Dockerfile.prod', "FROM node:20\n");

        $this->assertSame(['dockerfile' => 'Dockerfile.prod'], $this->probe()->evaluate($this->context()));
    }

    public function test_a_nested_dockerfile_is_found(): void
    {
        $this->write('docker/Dockerfile', "FROM node:20\n");

        $this->assertSame(['dockerfile' => 'docker/Dockerfile'], $this->probe()->evaluate($this->context()));
    }

    public function test_the_root_dockerfile_beats_a_nested_one(): void
    {
        $this->write('Dockerfile', "FROM node:20\n");
        $this->write('docker/Dockerfile', "FROM node:18\n");

        $this->assertSame('Dockerfile', $this->probe()->evaluate($this->context())['dockerfile']);
    }

    public function test_a_dockerfile_that_maps_the_hosts_uid_is_not_deployable(): void
    {
        // The Laravel Sail shape. Nothing on the tenant host supplies WWWUSER,
        // so the build either fails or bakes in whichever uid ran it.
        $this->write('Dockerfile', <<<'DOCKER'
        FROM ubuntu:22.04
        ARG WWWGROUP
        ARG WWWUSER
        RUN groupadd --force -g $WWWGROUP sail
        RUN useradd -ms /bin/bash --no-user-group -g $WWWGROUP -u $WWWUSER sail
        DOCKER);

        $this->assertFalse($this->probe()->evaluate($this->context()));
    }

    public function test_a_defaulted_uid_arg_is_deployable(): void
    {
        // Same shape, but the Dockerfile says what to use when nobody passes
        // one, so it builds standalone.
        $this->write('Dockerfile', <<<'DOCKER'
        FROM ubuntu:22.04
        ARG PUID=1000
        RUN adduser --uid $PUID app
        DOCKER);

        $this->assertSame(['dockerfile' => 'Dockerfile'], $this->probe()->evaluate($this->context()));
    }

    public function test_a_uid_variable_without_a_user_is_not_the_sail_shape(): void
    {
        // PUID passed to an entrypoint is normal for images that drop
        // privileges at runtime — it is only a workstation file when the
        // build itself creates the user.
        $this->write('Dockerfile', "FROM alpine\nENV PUID=\${PUID}\n");

        $this->assertSame(['dockerfile' => 'Dockerfile'], $this->probe()->evaluate($this->context()));
    }

    public function test_no_dockerfile_is_no_match(): void
    {
        $this->write('package.json', '{}');

        $this->assertFalse($this->probe()->evaluate($this->context()));
    }

    public function test_dispatcharr_takes_port_and_data_from_the_compose_service_running_its_image(): void
    {
        $this->writeDispatcharr();

        $this->assertSame([
            'dockerfile' => 'docker/Dockerfile',
            'port_hint' => 9191,
            'image_service' => [
                'file' => 'docker/docker-compose.yml',
                'service' => 'web',
                'matched_by' => 'image',
                'port' => 9191,
                'volumes' => ['/data'],
            ],
        ], $this->probe()->evaluate($this->fromRepository('https://github.com/Dispatcharr/Dispatcharr.git')));
    }

    public function test_an_exposed_port_wins_over_the_compose_service(): void
    {
        $this->write('Dockerfile', "FROM node:20 AS build\nFROM nginx:alpine\nEXPOSE 3000\n");
        $this->write('docker-compose.yml', "services:\n  web:\n    image: ghcr.io/acme/shop:latest\n    ports: ['9191:9191']\n");

        $this->assertSame(
            ['dockerfile' => 'Dockerfile', 'port_hint' => 3000],
            $this->probe()->evaluate($this->fromRepository('https://github.com/acme/shop'))
        );
    }

    public function test_an_expose_only_in_a_build_stage_gives_way_to_the_compose_port(): void
    {
        $this->write('Dockerfile', "FROM node:20 AS build\nEXPOSE 3000\nFROM nginx:alpine\n");
        $this->write('docker-compose.yml', "services:\n  web:\n    build: .\n    ports: ['8080:9191']\n");

        $this->assertSame(9191, $this->probe()->evaluate($this->context())['port_hint']);
    }

    public function test_the_compose_service_building_the_dockerfile_gives_its_port_and_volumes(): void
    {
        $this->write('docker/Dockerfile', "FROM python:3.12\n");
        $this->write('compose.yml', "services:\n  app:\n    build:\n      context: .\n      dockerfile: docker/Dockerfile\n    ports: ['8000:8000']\n    volumes: ['.:/app', 'media:/app/media']\nvolumes:\n  media:\n");

        $this->assertSame([
            'dockerfile' => 'docker/Dockerfile',
            'port_hint' => 8000,
            'image_service' => ['file' => 'compose.yml', 'service' => 'app', 'matched_by' => 'build', 'port' => 8000, 'volumes' => ['/app/media']],
        ], $this->probe()->evaluate($this->context()));
    }

    public function test_a_dockerfile_whose_cmd_only_prints_help_starts_as_the_compose_service_building_it(): void
    {
        $this->write('docker/Dockerfile', "FROM python:3.12-slim\nEXPOSE 8000 8080\nENTRYPOINT [\"serpscrap\"]\nCMD [\"--help\"]\n");
        $this->write('docker/compose.yml', "services:\n  app:\n    build:\n      context: ..\n      dockerfile: docker/Dockerfile\n"
            ."    entrypoint: ['python']\n    command: ['-m', 'serpscrap.api_server']\n    volumes: ['../data/cache:/var/lib/serpscrap/cache']\n");

        $this->assertSame([
            'dockerfile' => 'docker/Dockerfile',
            'port_hint' => 8000,
            'image_service' => [
                'file' => 'docker/compose.yml',
                'service' => 'app',
                'matched_by' => 'build',
                'port' => null,
                'volumes' => ['/var/lib/serpscrap/cache'],
                'start' => ['entrypoint' => ['python'], 'command' => ['-m', 'serpscrap.api_server']],
            ],
        ], $this->probe()->evaluate($this->context()));
    }

    public function test_a_dockerfile_with_its_own_start_keeps_it_whatever_the_compose_service_runs(): void
    {
        $this->write('Dockerfile', "FROM node:20\nEXPOSE 3000\nCMD [\"node\", \"server.js\"]\n");
        $this->write('compose.yml', "services:\n  app:\n    build: .\n    command: ['npm', 'run', 'dev']\n    volumes: ['uploads:/app/uploads']\nvolumes:\n  uploads:\n");

        $this->assertArrayNotHasKey('start', $this->probe()->evaluate($this->context())['image_service']);
    }

    public function test_no_service_running_the_image_changes_nothing(): void
    {
        $this->write('Dockerfile', "FROM nginx:alpine\n");
        $this->write('docker-compose.yml', "services:\n  web:\n    image: nginx:alpine\n    ports: ['9191:80']\n    volumes: ['./data:/data']\n");

        $this->assertSame(['dockerfile' => 'Dockerfile'], $this->probe()->evaluate($this->fromRepository('https://github.com/acme/shop')));
    }

    public function test_the_engines_own_compose_file_is_never_read(): void
    {
        $this->write('Dockerfile', "FROM nginx:alpine\n");
        $this->write('docker-compose.panelalpha.yml', "services:\n  app:\n    build: .\n    ports: ['8080:80']\n    volumes: ['data-data:/data']\n");

        $this->assertSame(['dockerfile' => 'Dockerfile'], $this->probe()->evaluate($this->context()));
    }

    private function writeDispatcharr(): void
    {
        $this->write('docker/Dockerfile', "FROM node:24 AS frontend-builder\nFROM ghcr.io/dispatcharr/dispatcharr:base AS final\nENTRYPOINT [\"/app/docker/entrypoint.sh\"]\n");
        foreach (RepositoryImageServiceTest::dispatcharrFiles() as $path => $yaml) {
            $this->write($path, $yaml);
        }
    }

    private function fromRepository(string $url): ProjectContext
    {
        $context = $this->context();

        return ProjectContext::make($context->projectDir, $context->files, $url);
    }
}
