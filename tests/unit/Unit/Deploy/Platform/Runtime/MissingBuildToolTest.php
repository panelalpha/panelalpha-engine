<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\MissingBuildTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MissingBuildToolTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'dash' => ['/bin/sh: 1: git: not found', 'git'],
            'npm script' => ["> masterzap@1.0.0 build\nsh: 1: python3: not found", 'python3'],
            'bash script' => ['./scripts/install-subfinder.sh: line 42: curl: command not found', 'curl'],
            'node spawn' => ['Error: spawn git ENOENT', 'git'],
            'node spawnSync' => ['Error: spawnSync make ENOENT', 'make'],
            'yarn' => ["error Couldn't find the binary git", 'git'],
            'node-gyp, older wording' => [
                "error /app/node_modules/deasync: Command failed.\nExit code: 1\nCommand: node ./build.js\n"
                ."gyp info using node-gyp@11.5.0\ngyp ERR! find Python\n"
                ."gyp ERR! find Python - executable path is \"\"\n"
                ."gyp ERR! find Python You need to install the latest version of Python.\n"
                ."gyp ERR! not ok",
                'python3',
            ],
            'node-gyp, current wording' => [
                "gyp ERR! find Python - executable path is \"\"\n"
                ."gyp ERR! stack Error: Could not find any Python installation to use\n"
                ."gyp ERR! not ok",
                'python3',
            ],
            'bun spawnSync' => ['Error: Executable not found in $PATH: "git"', 'git'],
        ];
    }

    #[DataProvider('failures')]
    public function test_the_missing_program_is_named(string $failure, string $tool): void
    {
        $this->assertSame($tool, MissingBuildTool::in($failure));
    }

    public function test_programs_the_full_image_lacks_too_are_not_named(): void
    {
        $this->assertNull(MissingBuildTool::in('scripts/prepare-standalone.sh: line 10: rsync: command not found'));
        $this->assertNull(MissingBuildTool::in('sh: 1: python: not found'));
        $this->assertNull(MissingBuildTool::in('sh: 1: bun: not found'));
    }

    public function test_a_failure_naming_no_program_is_not_a_missing_tool(): void
    {
        $this->assertNull(MissingBuildTool::in('Error: Cannot find module \'@rollup/rollup-linux-x64-gnu\''));
        $this->assertNull(MissingBuildTool::in('Type error: Property \'git\' does not exist on type'));
    }

    public function test_a_build_that_found_its_python_is_not_a_missing_tool(): void
    {
        $this->assertNull(MissingBuildTool::in(
            'gyp info find Python using Python version 3.11.2 found at "/usr/bin/python3"\ngyp info ok'
        ));
    }

    public function test_bun_naming_a_program_outside_the_set_is_not_a_missing_tool(): void
    {
        $this->assertNull(MissingBuildTool::in('Error: Executable not found in $PATH: "rsync"'));
    }

    public function test_the_apt_package_installs_the_named_program(): void
    {
        $this->assertSame('git', MissingBuildTool::aptPackage('git'));
        $this->assertSame('xz-utils', MissingBuildTool::aptPackage('xz'));
    }
}
