<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use PHPUnit\Framework\TestCase;

/**
 * The manifest's `output_directory` is what the host serves and chowns after a build, so it is taken inside the
 * project: relative, with no `..`, and not through a link the checkout commits.
 */
class ManifestOutputDirectoryTest extends TestCase
{
    use OutsideTheProject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTree();
    }

    protected function tearDown(): void
    {
        $this->removeTree();
        parent::tearDown();
    }

    private function outputDirectory(string $declared, ?string $resolver = null): mixed
    {
        return PlatformManifest::fromArray([
            'id' => 'built-site',
            'label' => 'Built site',
            'priority' => 500,
            'runtime' => 'command',
            'output_directory' => $declared,
            ...($resolver === null ? [] : ['output_from' => $resolver]),
            'detect' => ['file' => 'index.html'],
            'commands' => [],
        ])->describe(ProjectContext::at($this->project))['output_directory'];
    }

    public function test_an_output_directory_in_another_home_is_looked_for_below_the_project(): void
    {
        $this->assertSame(ltrim($this->outside, '/'), $this->outputDirectory($this->outside));
        $this->assertSame('bob/project', $this->outputDirectory('../../bob/project'));
        $this->assertSame('build/x', $this->outputDirectory('build/../../x'));
    }

    public function test_an_output_directory_that_links_out_is_dropped(): void
    {
        $this->linkInProject('dist', $this->outside);

        $this->assertNull($this->outputDirectory('dist'));
    }

    public function test_a_resolver_falls_back_to_its_own_default_for_one_that_links_out(): void
    {
        $this->linkInProject('out', $this->outside);

        $this->assertSame('.next', $this->outputDirectory('out', 'next-workspace'));
        $this->assertSame('build', $this->outputDirectory('build', 'next-workspace'));
    }

    public function test_the_output_directories_recipes_name_are_kept(): void
    {
        $this->dirInProject('build/client');

        $this->assertSame('dist', $this->outputDirectory('dist'));
        $this->assertSame('build/client', $this->outputDirectory('build/client'));
        $this->assertSame('.vitepress/dist', $this->outputDirectory('.vitepress/dist'));
    }
}
