<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Maintenance mode changes of one install sent at once each read the mode back while the other changed it: a request
 * to turn it off answered 422 "already activated", another a false "could not remove .maintenance".
 */
class MaintenanceLockTest extends TestCase
{
    /** The lock of alice's install as WordPress::for() names it, without a path or a service. */
    private const LOCK = 'wp-maintenance:alice::';

    /** @var list<list<string>> */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['wordpress.maintenance_lock_wait_seconds' => 0]);
    }

    public function test_a_change_while_another_change_of_the_install_runs_is_a_409_and_runs_nothing(): void
    {
        $held = Cache::lock(self::LOCK, 60);
        $this->assertTrue($held->get());

        try {
            $this->wordPress()->maintenance()->set(false);
            $this->fail('The change ran beside the one holding the install.');
        } catch (WordPressException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertStringContainsString('still running', $e->getMessage());
        } finally {
            $held->release();
        }

        $this->assertSame([], $this->ran);
    }

    public function test_a_change_runs_and_lets_the_next_one_in(): void
    {
        $this->assertSame(['enabled' => false, 'message' => 'Success: Deactivated Maintenance mode.'], $this->wordPress()->maintenance()->set(false));
        $this->assertSame(['enabled' => false, 'message' => 'Success: Deactivated Maintenance mode.'], $this->wordPress()->maintenance()->set(false));

        $next = Cache::lock(self::LOCK, 60);
        $this->assertTrue($next->get(), 'the lock was left held');
        $next->release();
    }

    /** WP-CLI as a site whose mode is off: deactivate succeeds, is-active answers off. */
    private function wordPress(): WordPress
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(function (array $args): array {
            $this->ran[] = $args;

            return ($args[1] ?? null) === 'is-active'
                ? ['exit_code' => 1, 'stdout' => '', 'stderr' => '']
                : ['exit_code' => 0, 'stdout' => "Success: Deactivated Maintenance mode.\n", 'stderr' => ''];
        });
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('hasGitProject')->andReturn(false);
        $user->shouldReceive('getTemplate')->andReturn('default');
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return new WordPress($user, WpCli::for($user));
    }
}
