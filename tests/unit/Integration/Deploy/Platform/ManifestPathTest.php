<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\ManifestPath;
use PHPUnit\Framework\TestCase;

/**
 * Every path a manifest names is taken as relative to the project, with no `.` or `..`, and every link on it is
 * followed: whatever it is resolved to has to still be inside the project.
 */
class ManifestPathTest extends TestCase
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

    public function test_an_absolute_path_to_another_home_is_taken_below_the_project(): void
    {
        $this->assertSame(
            $this->project.$this->outside.'/.env',
            ManifestPath::resolve($this->project, $this->outside.'/.env')
        );
        $this->assertSame(ltrim($this->outside, '/').'/.env', ManifestPath::relative($this->project, $this->outside.'/.env'));
    }

    public function test_climbing_out_never_changes_directory(): void
    {
        $this->assertSame($this->project.'/bob/project/.env', ManifestPath::resolve($this->project, '../../bob/project/.env'));
        $this->assertSame($this->project, ManifestPath::resolve($this->project, '..'));
    }

    public function test_a_dot_dot_in_the_middle_is_dropped(): void
    {
        $this->assertSame($this->project.'/a/x', ManifestPath::resolve($this->project, 'a/../../x'));
        $this->assertSame('a/x', ManifestPath::relative($this->project, './a/./../../x'));
    }

    public function test_a_link_out_of_the_checkout_is_refused(): void
    {
        $this->linkInProject('escape', $this->outside);

        $this->assertNull(ManifestPath::resolve($this->project, 'escape'));
        $this->assertNull(ManifestPath::resolve($this->project, 'escape/.env'));
        $this->assertNull(ManifestPath::resolve($this->project, 'escape/not/there/yet'));
        $this->assertNull(ManifestPath::relative($this->project, 'escape/.env'));
    }

    public function test_a_link_deeper_in_the_checkout_is_followed_too(): void
    {
        $this->dirInProject('deploy');
        $this->linkInProject('deploy/shared', $this->outside);

        $this->assertNull(ManifestPath::resolve($this->project, 'deploy/shared/docker-compose.panelalpha.yml'));
    }

    public function test_a_link_to_a_file_outside_is_refused(): void
    {
        $this->linkInProject('docker-compose.yml', $this->outside.'/docker-compose.panelalpha.yml');

        $this->assertNull(ManifestPath::resolve($this->project, 'docker-compose.yml'));
    }

    public function test_a_dangling_link_out_is_refused_rather_than_taken_for_a_file_to_create(): void
    {
        $this->linkInProject('dist', $this->outside.'/not-yet');

        $this->assertNull(ManifestPath::resolve($this->project, 'dist'));
        $this->assertNull(ManifestPath::resolve($this->project, 'dist/index.html'));
    }

    public function test_a_link_that_stays_inside_the_checkout_is_taken(): void
    {
        $this->dirInProject('releases/v2/public');
        $this->linkInProject('current', $this->project.'/releases/v2');

        $this->assertSame($this->project.'/current/public', ManifestPath::resolve($this->project, 'current/public'));
    }

    public function test_a_relative_path_inside_the_checkout_is_taken_as_written(): void
    {
        $this->inProject('upload/index.php', '<?php');
        $this->dirInProject('build/client');

        $this->assertSame($this->project.'/upload', ManifestPath::resolve($this->project, 'upload'));
        $this->assertSame($this->project.'/upload/index.php', ManifestPath::resolve($this->project, 'upload/index.php'));
        $this->assertSame('build/client', ManifestPath::relative($this->project, 'build/client/'));
        $this->assertSame('', ManifestPath::relative($this->project, '.'));
    }

    public function test_a_path_that_does_not_exist_yet_is_checked_through_its_real_parent(): void
    {
        $this->dirInProject('public');

        $this->assertSame($this->project.'/dist', ManifestPath::resolve($this->project, 'dist'));
        $this->assertSame($this->project.'/public/build/app.js', ManifestPath::resolve($this->project, 'public/build/app.js'));
    }

    public function test_a_nul_byte_is_refused(): void
    {
        $this->assertNull(ManifestPath::resolve($this->project, "public\0/../../etc"));
    }

    public function test_a_project_not_on_disk_yet_has_nothing_to_follow(): void
    {
        $this->assertSame($this->tree.'/carol/project/dist', ManifestPath::resolve($this->tree.'/carol/project', '/dist'));
    }

    public function test_a_project_that_is_itself_a_dangling_link_is_refused(): void
    {
        symlink($this->tree.'/nowhere', $this->tree.'/dave');

        $this->assertNull(ManifestPath::resolve($this->tree.'/dave', 'dist'));
    }
}
