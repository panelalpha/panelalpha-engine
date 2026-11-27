<?php

namespace Tests\Integration\Deploy\Platform\Dockerfile;

use App\Lib\Deploy\Platform\Dockerfile\BuildRecipe;
use App\Lib\Deploy\Platform\Dockerfile\CommandDockerfile;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The generic recipe: an official language image, the source, whatever the
 * manifest said to install and build, and the staged entrypoint.
 *
 * Go, Rust, Java and Python all deploy through this one writer - the
 * difference between them is entirely in the manifest, which is the point of
 * having manifests at all.
 */
class CommandDockerfileTest extends TestCase
{
    /**
     * @param array<string, mixed> $decision
     */
    private function render(array $decision): string
    {
        return (new CommandDockerfile(new BuildRecipe($decision)))->render();
    }

    public function test_the_manifests_image_and_commands_are_used(): void
    {
        $dockerfile = $this->render([
            'image' => 'golang:1.22',
            'install_command' => 'go mod download',
            'build_command' => 'go build -o /app/server ./cmd/server',
        ]);

        $this->assertStringContainsString('FROM golang:1.22', $dockerfile);
        $this->assertStringContainsString('RUN go mod download', $dockerfile);
        $this->assertStringContainsString('RUN go build -o /app/server ./cmd/server', $dockerfile);
    }

    public function test_a_step_the_manifest_did_not_name_is_not_emitted(): void
    {
        // `RUN` with nothing after it is a build failure on the first line.
        $dockerfile = $this->render(['image' => 'python:3.12', 'build_command' => '']);

        $this->assertStringNotContainsString("RUN \n", $dockerfile);
        $this->assertStringNotContainsString('RUN' . PHP_EOL, $dockerfile);
    }

    public function test_the_server_is_told_to_listen_where_the_proxy_looks(): void
    {
        // All interfaces rather than localhost: a server bound to loopback inside a
        // container answers nothing from outside it.
        $dockerfile = $this->render(['image' => 'python:3.12']);

        $this->assertStringContainsString('ENV HOST=' . TestNetwork::ANY, $dockerfile);
        $this->assertStringContainsString('ENV PORT=8000', $dockerfile);
        $this->assertStringContainsString('EXPOSE 8000', $dockerfile);
    }

    public function test_a_port_hint_reaches_both_the_environment_and_the_expose(): void
    {
        // These two must agree, or the proxy is pointed at a port nothing is
        // listening on.
        $dockerfile = $this->render(['image' => 'golang:1.22', 'port_hint' => 9000]);

        $this->assertStringContainsString('ENV PORT=9000', $dockerfile);
        $this->assertStringContainsString('EXPOSE 9000', $dockerfile);
    }

    public function test_the_manifests_environment_can_override_the_defaults(): void
    {
        $dockerfile = $this->render([
            'image' => 'python:3.12',
            'env' => ['HOST' => '::', 'DJANGO_SETTINGS_MODULE' => 'app.settings.production'],
        ]);

        $this->assertStringContainsString('ENV HOST=::', $dockerfile);
        $this->assertStringContainsString('ENV DJANGO_SETTINGS_MODULE=app.settings.production', $dockerfile);
        $this->assertStringNotContainsString('ENV HOST=' . TestNetwork::ANY, $dockerfile);
    }

    public function test_the_staged_entrypoint_is_installed_rather_than_a_start_command(): void
    {
        // ENTRYPOINT, not CMD, and the script branches on the deploy phase -
        // which is why migrations no longer run on every container restart.
        $dockerfile = $this->render(['image' => 'python:3.12']);

        $this->assertStringContainsString('ENTRYPOINT ["/panelalpha-entrypoint.sh"]', $dockerfile);
        $this->assertStringContainsString('RUN chmod +x /panelalpha-entrypoint.sh', $dockerfile);
        $this->assertStringNotContainsString('CMD ', $dockerfile);
    }

    public function test_the_source_is_copied_in(): void
    {
        $dockerfile = $this->render(['image' => 'python:3.12']);

        $this->assertStringContainsString('WORKDIR /app', $dockerfile);
        $this->assertStringContainsString('COPY . .', $dockerfile);
    }

    public function test_a_decision_with_no_image_still_produces_a_buildable_file(): void
    {
        $dockerfile = $this->render([]);

        $this->assertStringContainsString('FROM node:', $dockerfile);
    }

    /**
     * Memtly.Core's csproj runs `npm ci` during publish; the SDK image has no
     * Node, so the build died with MSB3073 / exit 127.
     */
    public function test_a_build_needing_node_gets_it_copied_into_the_build_stage(): void
    {
        $dockerfile = $this->render([
            'image' => 'mcr.microsoft.com/dotnet/sdk:10.0',
            'runtime_image' => 'mcr.microsoft.com/dotnet/aspnet:10.0',
            'output_directory' => 'out',
            'install_command' => 'dotnet publish -c Release -o out',
            'build_node_image' => 'node:20-bookworm-slim',
        ]);
        [$build, $runtime] = explode("\nFROM ", $dockerfile, 2);

        $this->assertStringContainsString('COPY --from=node:20-bookworm-slim /usr/local/bin/ /usr/local/bin/', $build);
        $this->assertStringContainsString('COPY --from=node:20-bookworm-slim /usr/local/lib/node_modules/', $build);
        $this->assertLessThan(strpos($build, 'RUN dotnet publish'), strpos($build, '--from=node:20'));
        $this->assertStringNotContainsString('node:20', $runtime, 'Node stays out of the image that runs');
    }

    public function test_a_build_not_needing_node_gets_none(): void
    {
        $dockerfile = $this->render([
            'image' => 'mcr.microsoft.com/dotnet/sdk:8.0',
            'runtime_image' => 'mcr.microsoft.com/dotnet/aspnet:8.0',
            'output_directory' => 'out',
        ]);

        $this->assertStringNotContainsString('node', $dockerfile);
    }

    /**
     * Ranger's antrun step runs python3, which maven:3.9-eclipse-temurin-21 does not carry; the
     * deploy died on `Cannot run program "python3"`. The layer sits before the source is copied,
     * so a rebuild of the same project reuses it.
     */
    public function test_a_build_that_runs_python3_installs_it_before_the_source_is_copied(): void
    {
        $dockerfile = $this->render([
            'image' => 'maven:3.9-eclipse-temurin-21',
            'build_command' => 'mvn -B -DskipTests package',
            'build_python' => true,
        ]);

        $this->assertStringContainsString('FROM maven:3.9-eclipse-temurin-21', $dockerfile);
        $this->assertStringContainsString(
            'RUN apt-get update && apt-get install -y --no-install-recommends python3',
            $dockerfile
        );
        $this->assertLessThan(
            strpos($dockerfile, 'COPY . .'),
            strpos($dockerfile, 'python3'),
            'the interpreter is installed ahead of the source, so the layer is cached'
        );
    }

    public function test_a_java_build_not_naming_python3_installs_nothing(): void
    {
        $dockerfile = $this->render(['image' => 'maven:3.9-eclipse-temurin-21']);

        $this->assertStringNotContainsString('python3', $dockerfile);
        $this->assertStringNotContainsString('apt-get', $dockerfile);
    }
}
