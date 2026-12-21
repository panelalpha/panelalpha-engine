<?php

namespace Tests\Integration\Deploy\Platform;

use App\Models\User;
use App\System;
use App\System\Filesystem as SystemFilesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\HostCompile;
use PHPUnit\Framework\TestCase;

/**
 * What a host build wrote is chowned to the account as root, and the build itself is free to replace its output
 * directory with a link: only directories still inside the checkout are handed over. A PHP app's frontend build runs
 * in its app_root, refused when that leads out.
 */
class HostCompileOutputInsideTest extends TestCase
{
    use OutsideTheProject;

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTree();
        $this->commands = [];
    }

    protected function tearDown(): void
    {
        $this->removeTree();
        parent::tearDown();
    }

    private function recordingSystem(): System
    {
        $test = $this;

        return new class($test) extends System
        {
            public function __construct(private object $test) {}

            public function filesystem(): SystemFilesystem
            {
                return new class($this) extends SystemFilesystem
                {
                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->ran(is_array($cmd) ? implode(' ', $cmd) : $cmd);

                return '';
            }
        };
    }

    public function ran(string $command): void
    {
        $this->commands[] = $command;
    }

    private function compile(): HostCompile
    {
        $model = new User;
        $model->username = 'alice';
        $model->details = ['UID' => 1001, 'GID' => 1001];

        $dind = $this->createStub(Dind::class);
        $dind->method('userModel')->willReturn($model);
        $dind->method('system')->willReturn($this->recordingSystem());

        return new HostCompile($dind);
    }

    /** @param  list<string>  $dirs */
    private function chownCompiled(array $dirs): void
    {
        (new \ReflectionMethod(HostCompile::class, 'chownCompiled'))->invoke($this->compile(), $this->project, $dirs);
    }

    public function test_an_output_directory_the_build_turned_into_a_link_out_is_not_chowned(): void
    {
        $this->dirInProject('node_modules');
        $this->linkInProject('dist', $this->outside);

        $this->chownCompiled(['dist', 'node_modules']);

        $this->assertSame([], array_filter($this->commands, fn (string $command): bool => str_contains($command, $this->outside) || str_contains($command, $this->project.'/dist')));
        $this->assertCount(1, $this->commands);
        $this->assertStringContainsString($this->project.'/node_modules', $this->commands[0]);
    }

    public function test_an_output_directory_inside_the_checkout_is_chowned(): void
    {
        $this->dirInProject('build/client');

        $this->chownCompiled(['build/client', '.']);

        $this->assertCount(2, $this->commands);
        $this->assertStringContainsString($this->project.'/build/client', $this->commands[0]);
        $this->assertStringNotContainsString($this->project.'/build', $this->commands[1]);
        $this->assertStringContainsString($this->project, $this->commands[1]);
    }

    public function test_a_php_frontend_build_refuses_an_app_root_that_links_out(): void
    {
        $this->linkInProject('www', $this->outside);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("app_root 'www' leads out of the project");

        $this->compile()->runForPhp($this->project, [], 'www');
    }
}
