<?php

namespace Tests\Integration\System\Project\Dind\Strategy;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Models\Domain;
use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Strategy\UserComposeStrategy;
use Tests\Integration\System\Project\LocalHostSystem;
use Tests\TestCase;

/**
 * Core reads the files a compose file includes or extends itself, so a link in the checkout to a file elsewhere in
 * the home would have it read and merged; `../` and absolute paths were already refused by their text.
 */
class UserComposeIncludeLinkTest extends TestCase
{
    private string $root;

    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->root = sys_get_temp_dir().'/pa-compose-include-link-'.bin2hex(random_bytes(4));
        $this->projectDir = $this->root.'/home/alice/project';
        mkdir($this->projectDir.'/docker', 0777, true);
        file_put_contents(
            $this->root.'/home/alice/elsewhere.yml',
            "services:\n  base:\n    image: outside/base\n  outside:\n    image: outside/app\n"
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_an_include_through_a_link_out_of_the_checkout_is_refused(): void
    {
        file_put_contents($this->projectDir.'/docker-compose.yml', "include: [inc.yml]\nservices:\n  web:\n    image: nginx:alpine\n");
        symlink('../elsewhere.yml', $this->projectDir.'/inc.yml');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('inc.yml, a link that leads outside the project');

        $this->refresh();
    }

    public function test_an_extends_file_through_a_link_out_of_the_checkout_is_refused(): void
    {
        file_put_contents(
            $this->projectDir.'/docker-compose.yml',
            "services:\n  web:\n    extends:\n      file: base.yml\n      service: base\n"
        );
        symlink($this->root.'/home/alice/elsewhere.yml', $this->projectDir.'/base.yml');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('base.yml, a link that leads outside the project');

        $this->refresh();
    }

    public function test_an_include_through_a_link_inside_the_checkout_is_merged(): void
    {
        file_put_contents($this->projectDir.'/docker/real.yml', "services:\n  worker:\n    image: busybox:latest\n");
        file_put_contents($this->projectDir.'/docker-compose.yml', "include: [inc.yml]\nservices:\n  web:\n    image: nginx:alpine\n");
        symlink('docker/real.yml', $this->projectDir.'/inc.yml');

        $this->refresh();

        $run = (string) file_get_contents($this->projectDir.'/'.EngineArtifacts::RUN_COMPOSE);
        $this->assertStringContainsString('busybox:latest', $run);
        $this->assertStringNotContainsString('outside/', $run);
    }

    private function refresh(): void
    {
        (new UserComposeStrategy($this->dind()))->refreshRunFile($this->projectDir, '1000:1000');
    }

    private function dind(): DindProject
    {
        $model = new class extends ModelsUser
        {
            public function save(array $options = []): bool
            {
                return true;
            }

            public function getMainDomain(): ?Domain
            {
                return null;
            }
        };
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'UID' => 1000, 'GID' => 1000, 'deploy_strategy' => 'compose']);
        $runtime = (new ProjectAggregate(new LocalHostSystem($this->root, $this->root.'/home'), $model))->runtime();
        $this->assertInstanceOf(DindProject::class, $runtime);

        return $runtime;
    }
}
