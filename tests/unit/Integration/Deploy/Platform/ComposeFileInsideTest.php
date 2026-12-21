<?php

namespace Tests\Integration\Deploy\Platform;

use App\System\Project\Dind\Strategy\UserComposeStrategy;
use Tests\Integration\System\Project\Dind\Strategy\StrategyHarness;
use Tests\TestCase;

/**
 * The compose file a deploy runs is read as root and written into the project's own run file, so it is read only
 * from inside the project: never through a link the checkout commits, nor from a path that names another home.
 */
class ComposeFileInsideTest extends TestCase
{
    use OutsideTheProject;
    use StrategyHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTree();
        $this->setUpHarness();
    }

    protected function tearDown(): void
    {
        $this->tearDownHarness();
        $this->removeTree();
        parent::tearDown();
    }

    private function strategy(): UserComposeStrategy
    {
        return new UserComposeStrategy($this->harnessDind(['UID' => 1001, 'GID' => 1001, 'memory_limit' => 1024]));
    }

    private function assertNotRun(string $composePath): void
    {
        try {
            $this->strategy()->apply(['compose_path' => $composePath], null, $this->dir, '1001:1001', 'src');
            $this->fail("{$composePath} was run");
        } catch (\RuntimeException $e) {
            $this->assertSame("The compose file {$composePath} is not inside the project, so it is not run", $e->getMessage());
        }
        $this->assertSame([], $this->eventsStartingWith("write {$this->dir}/docker-compose.panelalpha.yml "));
    }

    public function test_a_compose_file_behind_a_link_out_is_not_run(): void
    {
        symlink($this->outside, $this->dir.'/deploy');

        $this->assertNotRun($this->dir.'/deploy/docker-compose.panelalpha.yml');
    }

    public function test_a_compose_file_that_is_a_link_out_is_not_run(): void
    {
        symlink($this->outside.'/docker-compose.panelalpha.yml', $this->dir.'/docker-compose.yml');

        $this->assertNotRun($this->dir.'/docker-compose.yml');
    }

    public function test_another_accounts_run_file_is_not_run(): void
    {
        $this->assertNotRun($this->outside.'/docker-compose.panelalpha.yml');
    }

    public function test_a_compose_file_in_the_project_is_run(): void
    {
        $this->putFile('deploy/compose.prod.yml', "services:\n  app:\n    image: nginx:1.27\n    ports:\n      - \"8080:80\"\n");

        $this->strategy()->apply(['compose_path' => $this->dir.'/deploy/compose.prod.yml'], null, $this->dir, '1001:1001', 'src');

        $this->assertNotSame([], $this->eventsStartingWith("write {$this->dir}/docker-compose.panelalpha.yml "));
    }

    /** @return list<string> */
    private function eventsStartingWith(string $prefix): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (string $event): bool => str_starts_with((string) preg_replace('/^\[\d+ log lines\] /', '', $event), $prefix)
        ));
    }
}
