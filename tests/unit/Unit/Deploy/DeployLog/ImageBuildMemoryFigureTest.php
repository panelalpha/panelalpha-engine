<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use PHPUnit\Framework\TestCase;

/**
 * Flowplan on a GO! host: "It may use the project's memory limit or the server's build memory, whichever is
 * lower" reached GO! and Monitoring without the figure, as the `Image build memory` line was hundreds of build lines
 * above the tail they keep. The sentence now ends with the figure the build had.
 */
class ImageBuildMemoryFigureTest extends TestCase
{
    public function test_an_image_build_kill_names_the_figure_it_had(): void
    {
        $sentence = DeployFailureExplainer::match(
            '#26 ERROR: process "/bin/sh -c npm run build" did not complete successfully: cannot allocate memory'
        )['message'];

        $this->assertSame($sentence.' This build had 4096 MB.', DeployFailureExplainer::withImageBuildMemory($sentence, 4096));
    }

    public function test_a_turbopack_kill_in_the_account_names_the_figure_too(): void
    {
        $sentence = DeployFailureExplainer::match(
            "▲ Next.js 16.4.6 (Turbopack)\nCreating an optimized production build ...\n"
            .'#26 ERROR: process "/bin/sh -c npm run build" did not complete successfully: cannot allocate memory'
        )['message'];

        $this->assertStringContainsString('Turbopack', $sentence);
        $this->assertStringEndsWith('whichever is lower. This build had 8192 MB.', DeployFailureExplainer::withImageBuildMemory($sentence, 8192));
    }

    /** A host build's memory is not the image build's: its own sentence already names DEPLOY_BUILD_MEMORY alone. */
    public function test_a_host_build_kill_is_left_as_it_is(): void
    {
        $sentence = DeployFailureExplainer::match("next build\nKilled\n".DindHostBuilder::OOM_REPORT."\n")['message'];

        $this->assertSame($sentence, DeployFailureExplainer::withImageBuildMemory($sentence, 4096));
    }

    public function test_no_figure_or_another_failure_is_left_as_it_is(): void
    {
        $oom = DeployFailureExplainer::match('#26 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 137')['message'];

        $this->assertSame($oom, DeployFailureExplainer::withImageBuildMemory($oom, null));
        $this->assertSame($oom, DeployFailureExplainer::withImageBuildMemory($oom, 0));
        $this->assertSame('The build ran out of disk space.', DeployFailureExplainer::withImageBuildMemory('The build ran out of disk space.', 4096));
    }
}
