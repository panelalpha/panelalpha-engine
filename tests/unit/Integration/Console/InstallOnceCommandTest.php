<?php

namespace Tests\Integration\Console;

use App\System;
use Illuminate\Support\Facades\Artisan;
use Tests\Integration\System\Project\LocalHostSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** Projects an engine deployed once before a restart stopped repeating the install. */
class InstallOnceCommandTest extends TestCase
{
    use InMemoryDatabase;

    private const SCRIPT = "#!/bin/sh\nset -e\n\nPA_PHASE=\"\${PA_DEPLOY_PHASE:-upgrade}\"\n\nif [ \"\$PA_PHASE\" = \"install\" ]; then\n  seed\nfi\n";

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-install-once-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/home/alice/project/upload', 0777, true);
        $this->app->instance(System::class, new LocalHostSystem($this->root, $this->root.'/home'));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_mounted_boot_script_is_told_to_upgrade(): void
    {
        $this->project('success', 'install', './:/app');
        file_put_contents($this->script(), self::SCRIPT);

        $this->assertStringContainsString('A restart no longer runs them.', $this->runCommand());

        $this->assertStringContainsString("\nPA_PHASE=\"upgrade\"\n", (string) file_get_contents($this->script()));
        $this->assertStringNotContainsString('PA_DEPLOY_PHASE', (string) file_get_contents($this->script()));
    }

    public function test_an_app_in_a_subdirectory_has_its_script_there(): void
    {
        $this->project('partial', 'install', './upload:/app');
        file_put_contents($this->script('upload/'), self::SCRIPT);

        $this->runCommand();

        $this->assertStringContainsString("\nPA_PHASE=\"upgrade\"\n", (string) file_get_contents($this->script('upload/')));
    }

    public function test_a_first_deploy_that_never_succeeded_still_installs(): void
    {
        $this->project('failed', 'install', './:/app');
        file_put_contents($this->script(), self::SCRIPT);

        $this->assertStringContainsString('Nothing to change.', $this->runCommand());

        $this->assertSame(self::SCRIPT, file_get_contents($this->script()));
    }

    public function test_a_project_deployed_again_since_is_left_alone(): void
    {
        $this->project('success', 'upgrade', './:/app');
        file_put_contents($this->script(), self::SCRIPT);

        $this->assertStringContainsString('Nothing to change.', $this->runCommand());

        $this->assertSame(self::SCRIPT, file_get_contents($this->script()));
    }

    private function project(string $status, string $phase, string $mount): void
    {
        $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'deployment_status' => $status]);
        file_put_contents(
            $this->root.'/home/alice/project/docker-compose.panelalpha.yml',
            "services:\n  app:\n    image: demo\n    volumes:\n      - '{$mount}'\n    environment:\n      PA_DEPLOY_PHASE: {$phase}\n"
            ."    labels:\n      panelalpha.generated: php\n"
        );
    }

    private function script(string $directory = ''): string
    {
        return $this->root.'/home/alice/project/'.$directory.'panelalpha-entrypoint.sh';
    }

    private function runCommand(): string
    {
        $exit = Artisan::call('projects:install-once', ['--project' => 'alice']);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        return $output;
    }
}
