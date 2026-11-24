<?php

namespace Tests\Integration\System\Project;

use App\System\Project\Dind;
use App\System\Project\Dind\ContainerOperations;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\Paths;
use App\System\Project\Dind\ShellOperations;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** A stop or start around a volume copy that fails answers exit 1 rather than throwing, and is logged all the same. */
class CopyVolumesPauseFailureTest extends TestCase
{
    public function test_a_stop_that_fails_before_a_copy_is_logged_with_its_error(): void
    {
        Log::spy();

        $this->copyVolumes()->pauseForCopy();

        Log::shouldHaveReceived('warning')->once()->with('Could not stop inner app before copy', [
            'username' => 'acme',
            'exit_code' => 1,
            'stderr' => 'the account is not mapped',
        ]);
    }

    public function test_a_start_that_fails_after_a_copy_is_logged_with_its_error(): void
    {
        Log::spy();

        $this->copyVolumes()->resumeSourceAfterCopy();

        Log::shouldHaveReceived('warning')->once()->with('Could not start inner app after copy', [
            'username' => 'acme',
            'exit_code' => 1,
            'stderr' => 'the account is not mapped',
        ]);
    }

    private function copyVolumes(): CopyVolumes
    {
        $project = Mockery::mock(Dind::class);
        $project->shouldReceive('username')->andReturn('acme');
        $project->shouldReceive('userModel')->andThrow(new RuntimeException('the account is not mapped'));

        return new CopyVolumes($project, new ContainerOperations($project, new ShellOperations($project)), new Paths($project));
    }
}
