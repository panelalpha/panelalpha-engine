<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use Tests\TestCase;
use Tests\Integration\System\Project\LocalHostSystem;

/**
 * The app config's override is hardened while the strategy and the final `.env` are still unknown, so a mount
 * whose variable only the final `.env` sets passed; it is checked again once that `.env` is written. The compose
 * files the app starts from are checked again before each start, since the account can rewrite them.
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
        $this->assertSame(
            ['docker-compose.panelalpha.yml: app: volume ${ESCAPE_DIR:-./safe}:/srv/escape'],
            $this->dind(['ESCAPE_DIR' => '/var/run'])->environment()->refusedInComposeFiles()
        );
    }

    public function test_a_value_only_an_env_file_compose_reads_in_place_of_dotenv_holds_is_checked(): void
    {
        $dind = $this->dind();
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: project-app\n    volumes:\n      - \${ESCAPE_DIR:-./safe}:/srv/escape\n");
        file_put_contents($this->projectDir.'/'.EngineArtifacts::ENV_COMPOSE, "ESCAPE_DIR=/run\n");

        $this->assertSame(
            ['docker-compose.panelalpha.yml: app: volume ${ESCAPE_DIR:-./safe}:/srv/escape'],
            $dind->environment()->refusedInComposeFiles()
        );
    }

    public function test_a_line_only_compose_reads_as_a_variable_is_checked(): void
    {
        $dind = $this->dind();
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: project-app\n    volumes:\n      - \${ESCAPE_DIR:-./safe}:/srv/escape\n");
        foreach (['.env', EngineArtifacts::ENV_OVERRIDES, EngineArtifacts::ENV_COMPOSE] as $name) {
            file_put_contents($this->projectDir.'/'.$name, "ESCAPE_DIR: /run\n");
            $this->assertCount(1, $dind->environment()->refusedInComposeFiles(), $name);
            unlink($this->projectDir.'/'.$name);
        }
    }

    public function test_a_variable_set_to_nothing_is_told_from_one_not_set(): void
    {
        $dind = $this->dind();
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: project-app\n    volumes:\n      - ./safe\${UP+/../../docker}:/srv\n");
        $this->assertSame([], $dind->environment()->refusedInComposeFiles());

        file_put_contents($this->projectDir.'/'.EngineArtifacts::ENV_OVERRIDES, "UP=\n");

        $this->assertCount(1, $dind->environment()->refusedInComposeFiles());
    }

    public function test_a_variable_the_file_compose_reads_in_place_of_dotenv_lacks_is_unset(): void
    {
        $dind = $this->dind();
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: project-app\n    volumes:\n      - \${DATA_DIR:-/run}:/srv\n      - ./\${USER}:/u\n      - ./x\${PWD}:/p\n");
        file_put_contents($this->projectDir.'/.env', "DATA_DIR=./data\n");
        $this->assertSame([], $dind->environment()->refusedInComposeFiles());

        file_put_contents($this->projectDir.'/'.EngineArtifacts::ENV_COMPOSE, "DATA_DIR=./data\n");
        $this->assertSame([], $dind->environment()->refusedInComposeFiles());

        file_put_contents($this->projectDir.'/'.EngineArtifacts::ENV_COMPOSE, "# nothing\n");
        $this->assertCount(1, $dind->environment()->refusedInComposeFiles());
        $this->assertSame([['./data']], array_values(array_intersect_key($dind->environment()->forInterpolation(), ['DATA_DIR' => 0])));

        file_put_contents($this->projectDir.'/'.EngineArtifacts::ENV_OVERRIDES, "DATA_DIR=./data\n");
        $this->assertSame([], $dind->environment()->refusedInComposeFiles());
    }

    public function test_a_run_file_rewritten_with_a_host_mount_is_not_started(): void
    {
        $dind = $this->dind();
        $engineWrote = "services:\n  app:\n    image: nginx:alpine\n    volumes:\n      - './:/usr/share/nginx/html:ro'\n"
            ."      - type: bind\n        source: /var/lib/lxcfs/proc/meminfo\n        target: /proc/meminfo\n";
        file_put_contents($dind->userAppComposeFilePath(), $engineWrote);
        $dind->environment()->refuseEscapingComposeFiles();

        file_put_contents($dind->userAppComposeFilePath(), $engineWrote."      - /var/run/docker.sock:/srv/docker.sock\n");

        $this->expectExceptionMessage(
            'Not started: the compose files reach what hosting does not allow '
            .'(docker-compose.panelalpha.yml: app: volume /var/run/docker.sock:/srv/docker.sock). Redeploy the project, which writes them again.'
        );
        $dind->environment()->refuseEscapingComposeFiles();
    }

    public function test_what_only_the_accounts_variables_reach_is_told_from_what_the_file_reaches_itself(): void
    {
        $dind = $this->dind(['ESCAPE_DIR' => '/var/run']);
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: app\n    volumes:\n      - \${ESCAPE_DIR:-./safe}:/a\n");
        $this->assertSame([], $dind->environment()->refusedInComposeFilesWithoutAccountVars());

        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: app\n    volumes:\n      - /srv:/a\n");
        $this->assertSame(
            ['docker-compose.panelalpha.yml: app: volume /srv:/a'],
            $dind->environment()->refusedInComposeFilesWithoutAccountVars()
        );
    }

    public function test_a_directory_named_after_the_account_compose_runs_as_is_no_refusal(): void
    {
        $dind = $this->dind(['USER' => '../../etc']);
        file_put_contents($this->projectDir.'/.env', "LOGNAME=/var/run\n");
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: app\n    volumes:\n      - ./\${USER}/data:/a\n      - ./\${LOGNAME:-x}:/b\n");

        $this->assertSame([], $dind->environment()->refusedInComposeFiles());
    }

    public function test_the_home_of_the_account_by_variable_is_still_refused(): void
    {
        $dind = $this->dind();
        file_put_contents($dind->userAppComposeFilePath(), "services:\n  app:\n    image: app\n    volumes:\n      - \${HOME}/docker:/a\n      - /home/\${USER}/docker:/b\n");

        $this->assertCount(2, $dind->environment()->refusedInComposeFiles());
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
