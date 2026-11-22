<?php

namespace Tests\Integration\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use PHPUnit\Framework\TestCase;

/**
 * What `requires-python` resolves to: the engine default when the range allows it, else the allowed version nearest it, and
 * the floor when it names no known version.
 */
class RequiresPythonResolutionTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/requires-python-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function resolve(string $pyproject): array
    {
        file_put_contents($this->dir.'/pyproject.toml', $pyproject);
        $requirement = (new PythonRuntime)->resolve(ProjectContext::make($this->dir, ['pyproject.toml' => true]));
        $this->assertNotNull($requirement);

        return [$requirement->version, $requirement->constraint, $requirement->source];
    }

    public function test_a_constraint_without_a_minor_gets_the_engine_default(): void
    {
        $this->assertSame(
            [PythonRuntime::defaultVersion(), '*', 'engine default'],
            $this->resolve("[project]\nname = \"app\"\nrequires-python = \"*\"\n")
        );
    }

    public function test_a_minor_newer_than_every_known_version_is_taken_as_written(): void
    {
        $this->assertSame(
            ['3.99', '>=3.99', 'pyproject.toml requires-python'],
            $this->resolve("[project]\nname = \"app\"\nrequires-python = \">=3.99\"\n")
        );
    }

    public function test_a_commented_out_constraint_is_not_read(): void
    {
        $this->assertSame(
            ['3.12', '>=3.12', 'pyproject.toml requires-python'],
            $this->resolve("[project]\nname = \"app\"\n# requires-python = \">=3.8\"\nrequires-python = \">=3.12\"  # was >=3.8\n")
        );
    }

    /**
     * ADSDK-Agent (github.com/Felixz6/ADSDK-Agent) states `>=3.11` and pins `mitmproxy==12.2.1`, frozen on 3.12; the oldest
     * allowed version, 3.11, failed every install on "Could not find a version that satisfies the requirement".
     */
    public function test_an_open_lower_bound_gets_the_engine_default(): void
    {
        foreach (['>=3.11', '>=3.11,<4', '>=3.8', '>= 3.10', '>3.9', '~=3.10', '^3.11', '>=3.9,!=3.10.*'] as $constraint) {
            $this->assertSame(
                [PythonRuntime::defaultVersion(), $constraint, 'pyproject.toml requires-python'],
                $this->resolve("[project]\nname = \"app\"\nrequires-python = \"{$constraint}\"\n"),
                $constraint
            );
        }
    }

    public function test_a_floor_above_the_default_gets_the_oldest_known_version_at_it(): void
    {
        $this->assertSame(
            ['3.13', '>=3.13', 'pyproject.toml requires-python'],
            $this->resolve("[project]\nname = \"app\"\nrequires-python = \">=3.13\"\n")
        );
    }

    public function test_a_range_without_the_default_gets_the_allowed_version_nearest_it(): void
    {
        $cases = [
            '>=3.10,<3.12' => '3.11',
            '<3.11' => '3.10',
            '>=3.8,<3.11' => '3.10',
            '~=3.11.2' => '3.11',
            '==3.10.*' => '3.10',
            '==3.13' => '3.13',
            '<=3.11' => '3.11',
            '>=3.11,<3.12.5,!=3.12.*' => '3.11',
            '>=3.10,!=3.12.*' => '3.13',
            '>=3.12.1,<3.12.4' => '3.12',
        ];
        foreach ($cases as $constraint => $expected) {
            $this->assertSame(
                [$expected, $constraint, 'pyproject.toml requires-python'],
                $this->resolve("[project]\nname = \"app\"\nrequires-python = \"{$constraint}\"\n"),
                $constraint
            );
        }
    }

    public function test_a_range_no_known_version_satisfies_keeps_the_floor_reading(): void
    {
        $this->assertSame(
            ['3.12', '>=3.12,<3.11', 'pyproject.toml requires-python'],
            $this->resolve("[project]\nname = \"app\"\nrequires-python = \">=3.12,<3.11\"\n")
        );
        $this->assertSame(
            ['3.11', '>=3.11 or so', 'pyproject.toml requires-python'],
            $this->resolve("[project]\nname = \"app\"\nrequires-python = \">=3.11 or so\"\n")
        );
    }

    public function test_a_tool_only_pyproject_without_manage_py_is_not_python(): void
    {
        file_put_contents($this->dir.'/pyproject.toml', "[tool.ruff]\nline-length = 100\n");

        $this->assertNull((new PythonRuntime)->resolve(ProjectContext::make($this->dir, ['pyproject.toml' => true])));
    }
}
