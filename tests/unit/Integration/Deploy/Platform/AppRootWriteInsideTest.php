<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Compose\AppRoot;
use App\System\Project\Dind\Strategy\EntrypointWriter;
use Tests\Integration\System\Project\Dind\Strategy\StrategyHarness;
use Tests\TestCase;

/**
 * The engine writes the stage script and the SPA's API server into the app_root as root; a checkout that commits
 * that directory as a link out of itself would have them written into another account's tree.
 */
class AppRootWriteInsideTest extends TestCase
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

    public function test_an_app_root_that_links_out_is_refused(): void
    {
        $this->linkInProject('web', $this->outside);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("app_root 'web' leads out of the project");

        AppRoot::inside($this->project, ['app_root' => 'web']);
    }

    public function test_an_app_root_inside_the_checkout_is_written_to(): void
    {
        $this->dirInProject('web');

        $this->assertSame($this->project.'/web', AppRoot::inside($this->project, ['app_root' => 'web']));
        $this->assertSame($this->project.'/later', AppRoot::inside($this->project, ['app_root' => 'later']));
        $this->assertSame($this->project, AppRoot::inside($this->project, []));
    }

    public function test_the_stage_script_is_not_written_through_an_app_root_that_links_out(): void
    {
        symlink($this->outside, $this->dir.'/app');
        $this->putFile('.panelalpha/entrypoint.sh', "#!/bin/sh\nexec ./serve\n");

        try {
            (new EntrypointWriter($this->harnessDind()))->write(['app_root' => 'app'], $this->dir, '1001:1001');
            $this->fail('the stage script was written through a link out of the checkout');
        } catch (\RuntimeException $e) {
            $this->assertSame("app_root 'app' leads out of the project", $e->getMessage());
        }
        $this->assertSame([], $this->eventsStartingWith('write '));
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
