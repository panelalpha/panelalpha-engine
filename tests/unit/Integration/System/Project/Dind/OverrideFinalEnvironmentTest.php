<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use Tests\TestCase;
use Tests\Integration\System\Project\LocalHostSystem;

/**
 * The app config's override is hardened while the strategy and the final `.env` are still unknown, so a mount
 * whose variable only the final `.env` sets passed; it is checked again once that `.env` is written.
 */
class OverrideFinalEnvironmentTest extends TestCase
{
    private string $tmpRoot;

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->tmpRoot = sys_get_temp_dir().'/pa-override-env-'.bin2hex(random_bytes(4));
        $this->projectDir = $this->tmpRoot.'/home/alice/project';
        mkdir($this->projectDir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_a_mount_the_final_env_turns_into_a_host_path_is_taken_out(): void
    {
        $dind = $this->dind();
        file_put_contents($this->projectDir.'/.env', "ESCAPE_DIR=/var/run\n");
        file_put_contents($dind->userAppComposeOverridePath(), "services:\n  app:\n    volumes:\n      - \${ESCAPE_DIR:-./safe}:/srv/escape\n");

        $dind->strategy()->hardenOverrideWithFinalEnvironment(null);

        $this->assertStringNotContainsString('/srv/escape', (string) file_get_contents($dind->userAppComposeOverridePath()));
    }

    public function test_an_override_the_final_env_leaves_safe_is_left_byte_for_byte(): void
    {
        $dind = $this->dind();
        file_put_contents($this->projectDir.'/.env', "ESCAPE_DIR=./data\n");
        $raw = "# recipe comment\nservices:\n  app:\n    volumes:\n      - \${ESCAPE_DIR:-./safe}:/srv/data\n";
        file_put_contents($dind->userAppComposeOverridePath(), $raw);

        $dind->strategy()->hardenOverrideWithFinalEnvironment(null);

        $this->assertSame($raw, file_get_contents($dind->userAppComposeOverridePath()));
    }

    public function test_the_compose_files_report_what_a_new_variable_value_would_reach(): void
    {
        file_put_contents($this->dind()->userAppComposeFilePath(), "services:\n  app:\n    image: project-app\n    volumes:\n      - \${ESCAPE_DIR:-./safe}:/srv/escape\n");

        $this->assertSame([], $this->dind()->environment()->refusedInComposeFiles());
        $this->assertSame(['app: ${ESCAPE_DIR:-./safe}:/srv/escape'], $this->dind(['ESCAPE_DIR' => '/var/run'])->environment()->refusedInComposeFiles());
    }

    /** @param  array<string, string>  $envVars */
    private function dind(array $envVars = []): Dind
    {
        $model = new ModelsUser;
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'UID' => 1000, 'GID' => 1000, 'env_vars' => $envVars]);

        $runtime = (new ProjectAggregate(new LocalHostSystem($this->tmpRoot, $this->tmpRoot.'/home'), $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }
}
