<?php

namespace Tests\Unit\System\Project\Dind;

use App\System\Project\Dind\StepDiskLimit;
use PHPUnit\Framework\TestCase;
use Tests\Support\StepDiskLimitFixtures;

/**
 * What stops a running deploy step for disk -- the host minimum
 * and the project's own limit, which user quota never applied to the
 * account's Docker store.
 */
class StepDiskLimitTest extends TestCase
{
    use StepDiskLimitFixtures;

    public function test_a_project_exactly_at_its_limit_carries_on(): void
    {
        // The limit is a ceiling, not a floor: `du` at exactly 2000 MB is not over it.
        $limit = new StepDiskLimit($this->host(['/var/lib/docker' => 30 * 1024, '/home' => 30 * 1024], 2000 * 1024), 3 * self::GB, '/home/acme', 2000);

        $this->assertNull($limit->reason());
    }

    public function test_a_project_a_few_megabytes_over_states_figures_that_read_as_over_the_limit(): void
    {
        // A tenth of a GB would print "uses 2G, over its 2G disk limit" for a project 3 MB over.
        $limit = new StepDiskLimit($this->host(['/var/lib/docker' => 30 * 1024, '/home' => 30 * 1024], 2051 * 1024), 3 * self::GB, '/home/acme', 2048);

        $this->assertSame('the project uses 2.003G, over its 2G disk limit', $limit->reason());
    }

    public function test_a_project_within_a_megabyte_over_drops_the_figure(): void
    {
        $limit = new StepDiskLimit($this->host(['/var/lib/docker' => 30 * 1024, '/home' => 30 * 1024], 2048 * 1024 + 100), 3 * self::GB, '/home/acme', 2048);

        $this->assertSame('the project is over its 2G disk limit', $limit->reason());
    }

    public function test_room_on_both_carries_on(): void
    {
        $limit = new StepDiskLimit($this->host(['/var/lib/docker' => 30 * 1024, '/home' => 30 * 1024], 500 * 1024), 3 * self::GB, '/home/acme', 2000);

        $this->assertNull($limit->reason());
    }

    public function test_unlimited_projects_are_never_measured(): void
    {
        $host = $this->host(['/var/lib/docker' => 30 * 1024, '/home' => 30 * 1024], 99 * 1024 * 1024);

        $this->assertNull((new StepDiskLimit($host, 3 * self::GB, '/home/acme', -1))->reason());
        $this->assertNull((new StepDiskLimit($host, null, '/home/acme', null))->reason());
        $this->assertSame([], array_values(array_filter($host->asked, static fn (string $c): bool => str_starts_with($c, 'du '))));
    }

    /** A disk limit of 0 is a real zero cap (-1 is "no limit"), so a project that holds anything is over it. */
    public function test_a_zero_disk_limit_is_a_cap_and_not_no_limit(): void
    {
        $limit = new StepDiskLimit($this->host(['/var/lib/docker' => 30 * 1024, '/home' => 30 * 1024], 100), 3 * self::GB, '/home/acme', 0);

        $this->assertNotNull($limit->reason());
        $this->assertStringContainsString('disk limit', (string) $limit->reason());
    }

    public function test_unreadable_disks_carry_on(): void
    {
        $this->assertNull((new StepDiskLimit($this->host([], null), 3 * self::GB, '/home/acme', 2000))->reason());
    }
}
