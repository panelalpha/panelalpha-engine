<?php

namespace Tests\Unit\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\Python\BuildTooling;
use PHPUnit\Framework\TestCase;

/**
 * omnigent's `setup.py` subclasses `build_py` and builds its web UI with pnpm before it copies
 * sources, so `uv sync` stops with `Node.js not found on PATH` in a `python:*-slim` base that carries
 * no Node. Only a build whose setup script names a JS tool gets Node; a plain Python build keeps its
 * image.
 */
class BuildToolingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/python-build-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function write(string $path, string $contents): void
    {
        $full = $this->dir.'/'.$path;
        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }
        file_put_contents($full, $contents);
    }

    /** omnigent: `pnpm = shutil.which("pnpm")`, then `corepack pnpm` — the failure this fixes. */
    public function test_a_setup_script_that_runs_pnpm_needs_node(): void
    {
        $this->write('setup.py', <<<'PY'
            import shutil, subprocess

            pnpm = shutil.which("pnpm")
            if pnpm is None and corepack is None:
                raise SystemExit("omnigent build: pnpm not found on PATH")
            subprocess.run([pnpm, "install"], check=True)
            PY);
        $this->write('package.json', '{"name":"omnigent","packageManager":"pnpm@11.15.1"}');

        $this->assertSame(NodeRuntime::imageFor($this->dir), BuildTooling::nodeImageFor($this->dir));
    }

    public function test_an_npm_build_script_needs_node_too(): void
    {
        $this->write('setup.py', "subprocess.run([\"npm\", \"run\", \"build\"], check=True)\n");

        $this->assertNotNull(BuildTooling::nodeImageFor($this->dir));
    }

    /** A Python package that only builds a C extension shells out to a compiler, not to Node. */
    public function test_a_setup_script_without_a_js_tool_keeps_the_image(): void
    {
        $this->write('setup.py', <<<'PY'
            from setuptools import setup, Extension

            setup(name="fast", ext_modules=[Extension("fast._core", ["src/core.c"])])
            PY);

        $this->assertNull(BuildTooling::nodeImageFor($this->dir));
    }

    /**
     * `node` is a word in prose and a prefix of real distribution names, so the match is bounded the
     * way the Java detector is: a quoted command, not a mention.
     */
    public function test_a_mention_of_node_is_not_a_call_to_it(): void
    {
        $this->write('setup.py', <<<'PY'
            # nodeenv and node-fetch are irrelevant here; see the node in the docs.
            from setuptools import setup

            setup(name="plain")
            PY);

        $this->assertNull(BuildTooling::nodeImageFor($this->dir));
    }

    public function test_a_project_with_no_setup_script_keeps_the_image(): void
    {
        $this->write('pyproject.toml', "[project]\nname = \"app\"\n");

        $this->assertNull(BuildTooling::nodeImageFor($this->dir));
    }
}
