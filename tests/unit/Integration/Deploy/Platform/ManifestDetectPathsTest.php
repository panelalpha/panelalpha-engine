<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformMatcher;
use App\Lib\Deploy\Platform\ProjectContext;
use PHPUnit\Framework\TestCase;

/**
 * A manifest's `detect` and `when` conditions name files: `path`, `dir` and `contains`. They are looked for inside the
 * project only, so a rule cannot tell whether another account has a file, nor match on what it holds.
 */
class ManifestDetectPathsTest extends TestCase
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

    /** @param  array<string, mixed>  $condition */
    private function detects(array $condition): bool
    {
        return (new PlatformMatcher)->matches($condition, ProjectContext::at($this->project));
    }

    public function test_a_file_in_another_home_is_not_found(): void
    {
        $this->assertFalse($this->detects(['path' => '../../bob/project/.env']));
        $this->assertFalse($this->detects(['dir' => '../../bob/project']));
        $this->assertFalse($this->detects(['contains' => ['path' => '../../bob/project/.env', 'pattern' => 'bob-secret']]));
    }

    public function test_a_dot_dot_in_the_middle_does_not_climb_out(): void
    {
        $this->dirInProject('config');

        $this->assertFalse($this->detects(['path' => 'config/../../../bob/project/.env']));
    }

    public function test_a_link_out_of_the_checkout_is_not_followed(): void
    {
        $this->linkInProject('shared', $this->outside);

        $this->assertFalse($this->detects(['path' => 'shared/.env']));
        $this->assertFalse($this->detects(['dir' => 'shared']));
        $this->assertFalse($this->detects(['contains' => ['path' => 'shared/.env', 'pattern' => 'bob-secret']]));
    }

    public function test_files_in_the_project_are_found(): void
    {
        $this->inProject('config/app.php', "<?php return ['name' => 'phpBB'];\n");

        $this->assertTrue($this->detects(['path' => 'config/app.php']));
        $this->assertTrue($this->detects(['path' => '/config/app.php']));
        $this->assertTrue($this->detects(['dir' => 'config']));
        $this->assertTrue($this->detects(['contains' => ['path' => 'config/app.php', 'pattern' => 'phpBB']]));
    }

    public function test_a_file_not_there_is_not_found(): void
    {
        $this->assertFalse($this->detects(['path' => 'config/missing.php']));
    }
}
