<?php

namespace Tests\Unit\System\Project;

use App\System\Project\PhpHosting\PhpRuntime;
use App\System\Project\WpCliMemoryHint;
use PHPUnit\Framework\TestCase;

/**
 * Reading the account container's cgroup after a WP-CLI exit 137, and the line it gives the admin.
 */
class WpCliMemoryHintTest extends TestCase
{
    public function test_cgroup_v2_gives_both_counters_the_limit_and_the_peak(): void
    {
        $stats = WpCliMemoryHint::parse(implode("\n", [
            '[id]', 'b8c1', '4711',
            '[v2 memory.events]', 'low 0', 'high 0', 'max 12', 'oom 2', 'oom_kill 3', 'oom_group_kill 0',
            '[v2 memory.max]', '536870912',
            '[v2 memory.peak]', '536866816',
            '[v1 memory.oom_control]', '[v1 memory.limit_in_bytes]', '[v1 memory.max_usage_in_bytes]', '',
        ]));

        $this->assertSame(['id' => "b8c1\n4711", 'oom_kill' => 3, 'oom' => 2, 'limit_mb' => 512, 'peak_mb' => 511], $stats);
    }

    public function test_cgroup_v1_gives_the_kill_count_without_the_limit_count(): void
    {
        $stats = WpCliMemoryHint::parse(implode("\n", [
            '[id]', 'b8c1', '4711',
            '[v2 memory.events]', '[v2 memory.max]', '[v2 memory.peak]',
            '[v1 memory.oom_control]', 'oom_kill_disable 0', 'under_oom 0', 'oom_kill 1',
            '[v1 memory.limit_in_bytes]', '268435456',
            '[v1 memory.max_usage_in_bytes]', '268435456',
        ]));

        $this->assertSame(['id' => "b8c1\n4711", 'oom_kill' => 1, 'oom' => null, 'limit_mb' => 256, 'peak_mb' => 256], $stats);
    }

    public function test_no_limit_is_none_on_either_version(): void
    {
        $this->assertNull(WpCliMemoryHint::parse("[v2 memory.max]\nmax\n")['limit_mb']);
        $this->assertNull(WpCliMemoryHint::parse("[v1 memory.limit_in_bytes]\n9223372036854771712\n")['limit_mb']);
        $this->assertSame(['id' => '', 'oom_kill' => null, 'oom' => null, 'limit_mb' => null, 'peak_mb' => null], WpCliMemoryHint::parse("garbage\n"));
    }

    public function test_a_new_kill_at_the_limit_names_the_projects_limit(): void
    {
        $this->assertSame(
            'WP-CLI was killed (exit code 137): the project ran out of its memory limit (the project container has a memory limit of 512 MB, peak 511 MB). '
                ."Raise the project's memory limit, or make the command use less memory.",
            WpCliMemoryHint::describe(true, true, 512, 511),
        );
    }

    public function test_a_peak_from_before_the_limit_was_lowered_is_left_out(): void
    {
        $this->assertStringContainsString('(the project container has a memory limit of 256 MB)', WpCliMemoryHint::describe(true, true, 256, 440));
    }

    public function test_a_kill_is_the_time_bounds_own_only_once_the_bound_has_passed(): void
    {
        $this->assertFalse(PhpRuntime::timedOut(137, 3_000_000_000, 570));
        $this->assertTrue(PhpRuntime::timedOut(137, 580_000_000_000, 570));
        $this->assertTrue(PhpRuntime::timedOut(124, 570_000_000_000, 570));
        $this->assertFalse(PhpRuntime::timedOut(1, 580_000_000_000, 570));
    }

    public function test_a_new_kill_below_the_limit_names_the_server(): void
    {
        $this->assertSame(
            'WP-CLI was killed (exit code 137): the server ran out of memory, and the kernel killed it while the project was below its own limit '
                .'(the project container has a memory limit of 1024 MB, peak 300 MB).',
            WpCliMemoryHint::describe(true, false, 1024, 300),
        );
        $this->assertStringContainsString('the server ran out of memory', WpCliMemoryHint::describe(true, null, null, 300));
    }

    public function test_without_the_limit_count_a_peak_at_the_limit_counts_as_the_limit(): void
    {
        $this->assertStringContainsString('ran out of its memory limit', WpCliMemoryHint::describe(true, null, 256, 256));
        $this->assertStringContainsString('the server ran out of memory', WpCliMemoryHint::describe(true, null, 256, 100));
    }

    public function test_a_limit_reached_inside_a_project_without_one_names_the_inner_container(): void
    {
        $this->assertStringContainsString('a container inside the project reached its own memory limit', WpCliMemoryHint::describe(true, true, null, 900));
    }

    public function test_no_new_kill_says_something_else_stopped_it(): void
    {
        $this->assertSame(
            'WP-CLI was killed (exit code 137), but the project container recorded no out-of-memory kill '
                .'(the project container has no memory limit): something else stopped it.',
            WpCliMemoryHint::describe(false, false, null, null),
        );
        $this->assertStringContainsString('most likely for lack of memory', WpCliMemoryHint::describe(null, null, 512, 100));
    }
}
