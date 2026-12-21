<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use Tests\Integration\Deploy\Platform\OutsideTheProject;
use Tests\Support\FakeGitRunner;
use Tests\Support\TestableProjectGit;
use Tests\TestCase;

/**
 * Core reads a checkout's `.gitmodules` as www-data to rewrite ssh submodules over https: a committed link that
 * carries it into another account is not read, and the checkout counts as declaring no submodules.
 */
class GitmodulesInsideTest extends TestCase
{
    use OutsideTheProject;

    private const SSH_SUBMODULE = "[submodule \"lib\"]\n\tpath = lib\n\turl = git@github.com:org/lib.git\n";

    private const REWRITE = 'url.https://github.com/.insteadOf=git@github.com:';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->makeTree();
        file_put_contents($this->outside.'/.gitmodules', self::SSH_SUBMODULE);
    }

    protected function tearDown(): void
    {
        $this->removeTree();
        parent::tearDown();
    }

    public function test_a_gitmodules_linked_out_of_the_checkout_is_not_read(): void
    {
        $this->linkInProject('.gitmodules', $this->outside.'/.gitmodules');
        $runner = $this->runner();

        $this->assertFalse($this->git($runner)->initSubmodules());
        $this->assertSame([], $this->submoduleCommands($runner));
    }

    public function test_a_gitmodules_linked_inside_the_checkout_is_read(): void
    {
        $this->inProject('deploy/modules', self::SSH_SUBMODULE);
        $this->linkInProject('.gitmodules', 'deploy/modules');
        $runner = $this->runner();

        $this->assertTrue($this->git($runner)->initSubmodules());
        $this->assertContains(self::REWRITE, $this->submoduleCommands($runner)[0]);
    }

    private function runner(): FakeGitRunner
    {
        $runner = new FakeGitRunner;
        $runner->stdout = ['rev-parse --is-inside-work-tree' => "true\n"];

        return $runner;
    }

    private function git(FakeGitRunner $runner): TestableProjectGit
    {
        $model = new ModelsUser;
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind']);

        return new TestableProjectGit(new Project(new System, $model), 'project', $runner, $this->project);
    }

    /** @return list<list<string>> */
    private function submoduleCommands(FakeGitRunner $runner): array
    {
        return array_values(array_filter($runner->commands, static fn (array $cmd): bool => in_array('submodule', $cmd, true)));
    }
}
