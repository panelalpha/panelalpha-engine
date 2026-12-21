<?php

namespace Tests\Integration\Deploy\Platform;

use App\System\Project\Dind\Strategy\PhpStrategy;
use PHPUnit\Framework\TestCase;

/**
 * The PHP strategy probes the document root as root on the host before it hands it to Apache: a `docroot` the
 * checkout commits as a link out of the application is refused there, not probed.
 */
class PhpDocrootInsideTest extends TestCase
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

    private function docroot(mixed $declared): mixed
    {
        return (new \ReflectionMethod(PhpStrategy::class, 'docrootInside'))->invoke(null, $this->project, $declared);
    }

    public function test_a_docroot_that_links_out_is_refused(): void
    {
        $this->linkInProject('upload', $this->outside);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("docroot 'upload' leads out of the application");

        $this->docroot('upload');
    }

    public function test_a_docroot_inside_the_application_is_kept_as_declared(): void
    {
        $this->dirInProject('public');

        $this->assertSame('public', $this->docroot('public'));
        $this->assertSame('dist', $this->docroot('dist'));
        $this->assertSame('.', $this->docroot('.'));
        $this->assertNull($this->docroot(null));
    }
}
