<?php

namespace Tests\Unit\Http;

use App\Http\Resources\ContainerResource;
use PHPUnit\Framework\TestCase;

/** A crash-looping container read `exit_code: 0`, a clean exit, beside its own status text "Restarting (1)". */
class ContainerResourceExitCodeTest extends TestCase
{
    public function test_a_restarting_container_reports_the_last_exit_its_status_shows(): void
    {
        $row = ['Name' => 'project-web-1', 'Service' => 'web', 'State' => 'restarting', 'Status' => 'Restarting (1) 20 seconds ago', 'ExitCode' => 0];

        $this->assertSame(1, (new ContainerResource($row))->toArray(null)['exit_code']);
    }

    public function test_a_restarting_container_without_an_exit_code_in_its_row_reports_it_too(): void
    {
        $row = ['Name' => 'project-web-1', 'Service' => 'web', 'State' => 'restarting', 'Status' => 'Restarting (137) 2 seconds ago'];

        $this->assertSame(137, (new ContainerResource($row))->toArray(null)['exit_code']);
    }

    public function test_an_exited_container_keeps_the_code_compose_gives(): void
    {
        $row = ['Name' => 'project-web-1', 'Service' => 'web', 'State' => 'exited', 'Status' => 'Exited (7) 1 minute ago', 'ExitCode' => 7];

        $this->assertSame(7, (new ContainerResource($row))->toArray(null)['exit_code']);
    }

    public function test_a_running_container_is_0(): void
    {
        $row = ['Name' => 'project-web-1', 'Service' => 'web', 'State' => 'running', 'Status' => 'Up 5 minutes (healthy)', 'ExitCode' => 0];

        $this->assertSame(0, (new ContainerResource($row))->toArray(null)['exit_code']);
    }
}
