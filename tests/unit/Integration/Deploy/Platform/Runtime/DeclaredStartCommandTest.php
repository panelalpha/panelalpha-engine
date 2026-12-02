<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\DeclaredStartCommand;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A Node app started the way it tells a hosting platform to start it, not by its `start` script.
 *
 * tinykit's `start` is `node build/index.js`; its railway.toml starts `deploy/railway/start.sh`, which first runs the
 * PocketBase the app keeps its data in and waits for it with curl. Started from `start`, the app showed its setup page
 * and every call behind it failed.
 */
class DeclaredStartCommandTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/declared-start-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $contents);
    }

    private function declared(): ?DeclaredStartCommand
    {
        return DeclaredStartCommand::of(ProjectContext::at($this->dir));
    }

    /** @return array<string, mixed> */
    private function finalized(array $partial = []): array
    {
        $files = [];
        foreach (scandir($this->dir) ?: [] as $name) {
            if (is_file($this->dir.'/'.$name)) {
                $files[strtolower($name)] = true;
            }
        }

        return NodeRuntime::finalizeProject($partial + [
            'strategy' => 'sveltekit',
            'label' => 'SvelteKit',
            'runtime' => 'node',
            'port_hint' => 3000,
            'output_directory' => 'build',
            'default_build' => 'npx vite build',
            'default_start' => 'node build/index.js',
        ], $this->dir, $files);
    }

    private function tinykit(): void
    {
        $this->write('package.json', '{"scripts":{"build":"vite build","start":"node build/index.js"},"devDependencies":{"@sveltejs/kit":"^2"}}');
        $this->write('package-lock.json', '{}');
        $this->write('railway.toml', "[build]\nbuilder = \"nixpacks\"\nbuildCommand = \"npm install && npm run build\"\n\n"
            ."[deploy]\nstartCommand = \"chmod +x ./deploy/railway/start.sh && ./deploy/railway/start.sh\"\nrestartPolicyType = \"on_failure\"\n\n"
            ."[healthcheck]\npath = \"/tinykit\"\n");
        $this->write('deploy/railway/start.sh', "#!/bin/bash\nset -e\n# Wait for Pocketbase to be ready\necho \"Waiting for Pocketbase to start...\"\n"
            .'./pocketbase/pocketbase serve --http='.TestNetwork::LOOPBACK.":8091 &\nfor i in {1..30}; do\n"
            ."\tif curl -s http://".TestNetwork::LOOPBACK.":8091/api/health > /dev/null 2>&1; then\n\t\tbreak\n\tfi\n\tsleep 1\ndone\nnode build/index.js\n");
    }

    // -------------------------------------------------------------------------
    // Where the command comes from
    // -------------------------------------------------------------------------

    public function test_railway_toml_deploy_start_command_is_read(): void
    {
        $this->tinykit();

        $declared = $this->declared();

        $this->assertNotNull($declared);
        $this->assertSame('chmod +x ./deploy/railway/start.sh && ./deploy/railway/start.sh', $declared->command);
        $this->assertSame('railway.toml', $declared->source);
    }

    public function test_a_start_command_key_outside_the_deploy_table_is_not_read(): void
    {
        $this->write('railway.toml', "[build]\nstartCommand = \"node wrong.js\"\n\n[healthcheck]\npath = \"/\"\n");

        $this->assertNull($this->declared());
    }

    public function test_a_literal_toml_string_is_read_as_written(): void
    {
        $this->write('railway.toml', "[deploy] # how Railway starts it\nstartCommand = 'node server.js --port \$PORT'\n");

        $this->assertSame('node server.js --port $PORT', $this->declared()?->command);
    }

    public function test_a_basic_toml_string_has_its_escapes_read(): void
    {
        $this->write('railway.toml', "[deploy]\nstartCommand = \"sh -c \\\"node server.js\\\"\"\n");

        $this->assertSame('sh -c "node server.js"', $this->declared()?->command);
    }

    public function test_railway_json_wins_over_railway_toml_and_a_procfile(): void
    {
        $this->write('railway.json', '{"$schema":"https://railway.com/railway.schema.json","deploy":{"startCommand":"node api.js"}}');
        $this->write('railway.toml', "[deploy]\nstartCommand = \"node toml.js\"\n");
        $this->write('Procfile', "web: node procfile.js\n");

        $this->assertSame('node api.js', $this->declared()?->command);
        $this->assertSame('railway.json', $this->declared()?->source);
    }

    public function test_nixpacks_start_cmd_wins_over_a_procfile(): void
    {
        $this->write('nixpacks.toml', "[phases.build]\ncmds = [\"npm run build\"]\n\n[start]\ncmd = \"npm run serve\"\n");
        $this->write('Procfile', "web: node procfile.js\n");

        $this->assertSame('npm run serve', $this->declared()?->command);
        $this->assertSame('nixpacks.toml', $this->declared()?->source);
    }

    public function test_a_procfile_web_line_is_read_and_its_other_processes_are_not(): void
    {
        $this->write('Procfile', "release: npx prisma migrate deploy\nworker: node worker.js\nweb: node server.js\n");

        $this->assertSame('node server.js', $this->declared()?->command);
        $this->assertSame('Procfile', $this->declared()?->source);
    }

    public function test_config_without_a_start_command_declares_nothing(): void
    {
        $this->write('railway.json', '{"build":{"builder":"NIXPACKS"},"deploy":{"restartPolicyType":"ON_FAILURE"}}');
        $this->write('railway.toml', "[deploy]\nstartCommand = \"  \"\n");
        $this->write('Procfile', "worker: node worker.js\n");

        $this->assertNull($this->declared());
    }

    public function test_a_railway_json_that_is_not_json_falls_through_to_the_next_file(): void
    {
        $this->write('railway.json', '{ not json');
        $this->write('Procfile', "web: node server.js\n");

        $this->assertSame('node server.js', $this->declared()?->command);
    }

    // -------------------------------------------------------------------------
    // The Node decision
    // -------------------------------------------------------------------------

    public function test_the_declared_command_beats_the_start_script(): void
    {
        $this->tinykit();

        $this->assertSame('chmod +x ./deploy/railway/start.sh && ./deploy/railway/start.sh', $this->finalized()['start_command']);
    }

    public function test_without_a_declaration_the_start_script_still_starts_the_app(): void
    {
        $this->write('package.json', '{"scripts":{"build":"vite build","start":"node build/index.js"}}');
        $this->write('package-lock.json', '{}');

        $this->assertSame('npm start', $this->finalized()['start_command']);
    }

    public function test_a_declared_command_beats_the_entry_point_default(): void
    {
        $this->write('package.json', '{"name":"svc","main":"lib/server.js"}');
        $this->write('Procfile', "web: node lib/cluster.js\n");

        $resolved = $this->finalized(['strategy' => 'express', 'default_start' => 'node index.js']);

        $this->assertSame('node lib/cluster.js', $resolved['start_command']);
    }

    public function test_a_static_recipe_gets_no_start_command_from_a_procfile(): void
    {
        $this->write('package.json', '{"scripts":{"build":"vite build"}}');
        $this->write('Procfile', "web: npx serve dist\n");

        $this->assertSame('', $this->finalized(['strategy' => 'vite', 'runtime' => 'nginx', 'default_start' => ''])['start_command']);
    }

    public function test_a_workspace_package_keeps_its_own_start(): void
    {
        $this->write('package.json', '{"workspaces":["apps/*"],"scripts":{"start:web":"node apps/web/server.js"}}');
        $this->write('Procfile', "web: node root.js\n");

        $resolved = $this->finalized(['workspace_relative' => 'apps/web', 'workspace_slug' => 'web', 'workspace_package' => '@acme/web']);

        $this->assertSame('npm run start:web', $resolved['start_command']);
    }

    // -------------------------------------------------------------------------
    // The image the start script needs
    // -------------------------------------------------------------------------

    public function test_a_start_script_polling_with_curl_gets_the_full_image(): void
    {
        $this->tinykit();

        $this->assertTrue(DeclaredStartCommand::needsFullImage(ProjectContext::at($this->dir)));
        $this->assertSame('node:22-bookworm', Images::nodeImage($this->dir));
    }

    public function test_curl_in_the_command_itself_gets_the_full_image(): void
    {
        $this->write('package.json', '{}');
        $this->write('Procfile', "web: curl -fsSL https://example.test/seed.json -o seed.json && node server.js\n");

        $this->assertSame('node:22-bookworm', Images::nodeImage($this->dir));
    }

    public function test_a_start_script_without_curl_keeps_the_slim_image(): void
    {
        $this->write('package.json', '{}');
        $this->write('railway.toml', "[deploy]\nstartCommand = \"./start.sh\"\n");
        $this->write('start.sh', "#!/bin/sh\n# no curl or wget needed here\necho \"curl is not used\"\nnode server.js\n");

        $this->assertFalse(DeclaredStartCommand::needsFullImage(ProjectContext::at($this->dir)));
        $this->assertSame('node:22-bookworm-slim', Images::nodeImage($this->dir));
    }

    public function test_a_script_outside_the_project_is_not_read(): void
    {
        $this->write('package.json', '{}');
        $this->write('Procfile', "web: ../outside.sh\n");

        $this->assertFalse(DeclaredStartCommand::needsFullImage(ProjectContext::at($this->dir)));
    }

    public function test_curl_with_no_declared_command_changes_nothing(): void
    {
        $this->write('package.json', '{"scripts":{"start":"node server.js"}}');
        $this->write('start.sh', 'curl -s http://'.TestNetwork::LOOPBACK.":8091/api/health\n");

        $this->assertSame('node:22-bookworm-slim', Images::nodeImage($this->dir));
    }
}
