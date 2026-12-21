<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use PHPUnit\Framework\TestCase;

/**
 * `app_root` and `docroot` are checked by name when the manifest loads; a link the checkout commits under that
 * name is followed when the project is described, and one that leads out fails the manifest.
 */
class ManifestOwnRootsTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $roots
     * @return array<string, mixed>
     */
    private function describe(array $roots): array
    {
        return PlatformManifest::fromArray([
            'id' => 'subtree-app',
            'label' => 'Subtree app',
            'priority' => 500,
            'runtime' => 'command',
            'detect' => ['file' => 'composer.json'],
            'commands' => [],
            ...$roots,
        ])->describe(ProjectContext::at($this->project));
    }

    public function test_an_app_root_that_links_out_of_the_checkout_fails_the_manifest(): void
    {
        $this->linkInProject('phpBB', $this->outside);

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage("subtree-app: app_root 'phpBB' leads out of the project");

        $this->describe(['app_root' => 'phpBB']);
    }

    public function test_a_docroot_that_links_out_of_the_application_fails_the_manifest(): void
    {
        $this->dirInProject('phpBB');
        $this->linkInProject('phpBB/upload', $this->outside);

        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage("subtree-app: docroot 'upload' leads out of the application");

        $this->describe(['app_root' => 'phpBB', 'docroot' => 'upload']);
    }

    public function test_an_app_root_and_docroot_inside_the_checkout_are_kept(): void
    {
        $this->dirInProject('phpBB/upload');

        $decision = $this->describe(['app_root' => 'phpBB', 'docroot' => 'upload']);

        $this->assertSame('phpBB', $decision['app_root']);
        $this->assertSame('upload', $decision['docroot']);
    }

    public function test_a_docroot_not_built_yet_is_kept(): void
    {
        $this->assertSame('dist', $this->describe(['docroot' => 'dist'])['docroot']);
        $this->assertSame('.', $this->describe(['docroot' => '.'])['docroot']);
    }
}
