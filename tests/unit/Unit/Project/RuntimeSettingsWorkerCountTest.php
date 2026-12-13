<?php

namespace Tests\Unit\Project;

use App\Lib\Project\RuntimeSettings;
use PHPUnit\Framework\TestCase;

/**
 * A worker count lsphp cannot run with (PHP_LSAPI_CHILDREN=-1 caps the vhost at one request) falls back to the default,
 * as any other unusable value does, and a save is refused before it is stored.
 */
class RuntimeSettingsWorkerCountTest extends TestCase
{
    public function test_a_worker_count_below_one_falls_back_to_the_default(): void
    {
        foreach (['0', '-1', '-2'] as $children) {
            $this->assertSame('35', RuntimeSettings::lsphp("PHP_LSAPI_CHILDREN={$children}\nPHP_LSAPI_MAX_REQUESTS=5000")['PHP_LSAPI_CHILDREN'], $children);
        }
        $this->assertSame('1', RuntimeSettings::lsphp('PHP_LSAPI_CHILDREN=1')['PHP_LSAPI_CHILDREN']);
        $this->assertSame('5000', RuntimeSettings::lsphp('PHP_LSAPI_MAX_REQUESTS=5000')['PHP_LSAPI_MAX_REQUESTS']);
    }

    public function test_a_worker_count_below_one_is_a_problem_and_a_positive_one_is_not(): void
    {
        foreach (['0', '-1', '1.5', 'many'] as $children) {
            $problem = RuntimeSettings::lsphpProblem("PHP_LSAPI_CHILDREN={$children}");
            $this->assertNotNull($problem, $children);
            $this->assertStringStartsWith("PHP_LSAPI_CHILDREN={$children} is not a number of PHP workers", $problem);
        }
        foreach (["PHP_LSAPI_CHILDREN=35\nPHP_LSAPI_MAX_REQUESTS=5000", 'PHP_LSAPI_CHILDREN=1', 'PHP_LSAPI_MAX_REQUESTS=500', '', null] as $raw) {
            $this->assertNull(RuntimeSettings::lsphpProblem($raw), var_export($raw, true));
        }
    }
}
