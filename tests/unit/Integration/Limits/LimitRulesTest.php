<?php

namespace Tests\Integration\Limits;

use App\Http\Requests\UserUpdateRequest;
use App\Lib\Host\HostCpus;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\NewProjectRules;
use App\Rules\UnlimitedOrAtLeastZero;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What the REST create and update rules (and the MCP tools on them) take for each limit. */
class LimitRulesTest extends TestCase
{
    /** A quota of 0 leaves the account no room to set up its home. */
    private const REFUSING_ZERO = [
        'disk_space_limit',
        'inodes_limit',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        HostMemoryProbe::fake(new HostMemory(3809));
        HostCpus::fake(4);
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        HostCpus::fake(null);
        parent::tearDown();
    }

    #[DataProvider('everyRuleSet')]
    public function test_every_limit_but_memory_accepts_minus_one(string $ruleSet): void
    {
        foreach (self::limitsBut('memory_limit') as $key) {
            $this->assertTrue($this->passes($ruleSet, $key, -1), "{$ruleSet} {$key} refused -1");
        }
    }

    #[DataProvider('everyRuleSet')]
    public function test_below_minus_one_is_refused(string $ruleSet): void
    {
        foreach (self::limitsBut('memory_limit') as $key) {
            $this->assertFalse($this->passes($ruleSet, $key, -2), "{$ruleSet} {$key} took -2");
        }
    }

    #[DataProvider('everyRuleSet')]
    public function test_a_value_between_minus_one_and_zero_is_refused(string $ruleSet): void
    {
        foreach (self::limitsBut('memory_limit') as $key) {
            foreach ([-0.5, -0.001, -1.5, '-0.5'] as $value) {
                $this->assertFalse($this->passes($ruleSet, $key, $value), "{$ruleSet} {$key} took {$value}");
            }
        }
    }

    #[DataProvider('everyRuleSet')]
    public function test_zero_and_a_real_value_are_accepted(string $ruleSet): void
    {
        foreach (self::limitsBut('memory_limit') as $key) {
            $real = $key === 'cpu_limit' ? 1 : 1000;
            if (! in_array($key, self::REFUSING_ZERO, true)) {
                $this->assertTrue($this->passes($ruleSet, $key, 0), "{$ruleSet} {$key} refused 0");
            }
            $this->assertTrue($this->passes($ruleSet, $key, $real), "{$ruleSet} {$key} refused {$real}");
            $this->assertTrue($this->passes($ruleSet, $key, '-1'), "{$ruleSet} {$key} refused '-1'");
        }
        $this->assertTrue($this->passes($ruleSet, 'cpu_limit', 0.5));
        $this->assertTrue($this->passes($ruleSet, 'cpu_limit', -1.0));
    }

    /** Docker refuses a container more CPUs than the host has, or less than 0.01, so the limit is refused too. */
    #[DataProvider('everyRuleSet')]
    public function test_a_cpu_limit_docker_cannot_apply_is_refused(string $ruleSet): void
    {
        $rules = $this->rules($ruleSet);

        $this->assertTrue($this->passes($ruleSet, 'cpu_limit', 4));
        $this->assertTrue($this->passes($ruleSet, 'cpu_limit', 0.01));
        $this->assertSame(
            ['The CPU limit must be -1 for unlimited, or at most 4, the CPUs this server has.'],
            Validator::make(['cpu_limit' => 4.5], ['cpu_limit' => $rules['cpu_limit']])->errors()->get('cpu_limit'),
        );
        $this->assertFalse($this->passes($ruleSet, 'cpu_limit', 0.005));
    }

    #[DataProvider('everyRuleSet')]
    public function test_a_refused_limit_says_what_it_takes(string $ruleSet): void
    {
        $rules = $this->rules($ruleSet);
        $rule = collect($rules['cpu_limit'])->first(static fn (mixed $r): bool => $r instanceof UnlimitedOrAtLeastZero);

        $this->assertFalse(Validator::make(['cpu_limit' => -0.5], ['cpu_limit' => $rules['cpu_limit']])->passes());
        $this->assertSame([
            'field' => 'cpu_limit',
            'code' => 'cpu_limit_min',
            'message' => 'The cpu limit must be -1 for unlimited, or 0 or more.',
            'expected' => '-1 for unlimited, or 0 or more',
            'examples' => ['-1', '0'],
        ], $rule->problem());
    }

    /** `integer` takes JSON true as 1, so a disk limit of true must not become a 1 MB quota. */
    #[DataProvider('everyRuleSet')]
    public function test_true_or_false_is_not_a_limit(string $ruleSet): void
    {
        foreach (ResourceLimit::keys() as $key) {
            foreach ([true, false] as $value) {
                $this->assertFalse($this->passes($ruleSet, $key, $value), "{$ruleSet} {$key} took ".var_export($value, true));
            }
        }
        $rules = $this->rules($ruleSet);
        $this->assertSame(
            ['The disk space limit must be a number, not true or false: -1 for unlimited, or 0 or more.'],
            Validator::make(['disk_space_limit' => true], ['disk_space_limit' => $rules['disk_space_limit']])->errors()->get('disk_space_limit'),
        );
        $this->assertSame(
            ['The memory limit must be a number of MB, not true or false.'],
            Validator::make(['memory_limit' => true], ['memory_limit' => $rules['memory_limit']])->errors()->get('memory_limit'),
        );
    }

    /** A size whose block count does not fit an int (999999999999999999 MB) is refused, not reported as set. */
    #[DataProvider('everyRuleSet')]
    public function test_a_disk_limit_no_quota_can_carry_is_refused(string $ruleSet): void
    {
        $this->assertTrue($this->passes($ruleSet, 'disk_space_limit', ResourceLimit::MAX_DISK_SPACE_MB));
        $this->assertFalse($this->passes($ruleSet, 'disk_space_limit', ResourceLimit::MAX_DISK_SPACE_MB + 1));
        $this->assertFalse($this->passes($ruleSet, 'disk_space_limit', 999999999999999999));
    }

    /** A 0 MB quota leaves the account no room to set up its home. */
    #[DataProvider('everyRuleSet')]
    public function test_a_disk_limit_of_zero_is_refused(string $ruleSet): void
    {
        $rules = $this->rules($ruleSet);

        foreach ([0, '0'] as $value) {
            $this->assertFalse($this->passes($ruleSet, 'disk_space_limit', $value), "{$ruleSet} disk_space_limit took ".var_export($value, true));
        }
        $this->assertTrue($this->passes($ruleSet, 'disk_space_limit', 1));
        $this->assertSame(
            ['The disk space limit must be -1 for unlimited, or 1 MB or more: a project cannot set up its home in 0 MB.'],
            Validator::make(['disk_space_limit' => 0], ['disk_space_limit' => $rules['disk_space_limit']])->errors()->get('disk_space_limit'),
        );
    }

    /** setquota refuses 2^63-1 inodes as an integer overflow and then sets nothing, not even the disk limit of the call. */
    #[DataProvider('everyRuleSet')]
    public function test_an_inode_limit_setquota_cannot_parse_is_refused(string $ruleSet): void
    {
        $this->assertSame(1099511627776, ResourceLimit::MAX_INODES);
        $this->assertTrue($this->passes($ruleSet, 'inodes_limit', ResourceLimit::MAX_INODES));
        $this->assertFalse($this->passes($ruleSet, 'inodes_limit', ResourceLimit::MAX_INODES + 1));
        $this->assertFalse($this->passes($ruleSet, 'inodes_limit', PHP_INT_MAX));
    }

    #[DataProvider('everyRuleSet')]
    public function test_an_inodes_limit_of_zero_is_refused(string $ruleSet): void
    {
        $rules = $this->rules($ruleSet);

        foreach ([0, '0'] as $value) {
            $this->assertFalse($this->passes($ruleSet, 'inodes_limit', $value), "{$ruleSet} inodes_limit took ".var_export($value, true));
        }
        $this->assertTrue($this->passes($ruleSet, 'inodes_limit', 1));
        $this->assertSame(
            ['The inodes limit must be -1 for unlimited, or 1 or more: a project cannot set up its home with 0 inodes.'],
            Validator::make(['inodes_limit' => 0], ['inodes_limit' => $rules['inodes_limit']])->errors()->get('inodes_limit'),
        );
    }

    #[DataProvider('everyRuleSet')]
    public function test_null_still_means_not_set(string $ruleSet): void
    {
        foreach (self::limitsBut('memory_limit') as $key) {
            $this->assertTrue($this->passes($ruleSet, $key, null), "{$ruleSet} {$key} refused null");
        }
    }

    #[DataProvider('everyRuleSet')]
    public function test_memory_refuses_minus_one_and_takes_a_real_value(string $ruleSet): void
    {
        $this->assertFalse($this->passes($ruleSet, 'memory_limit', -1));
        $this->assertFalse($this->passes($ruleSet, 'memory_limit', 0));
        $this->assertTrue($this->passes($ruleSet, 'memory_limit', 512));
    }

    /** Docker takes 6 MB, but a PHP hosting account below 32 MB cannot run its web server, PHP-FPM and Redis. */
    #[DataProvider('everyRuleSet')]
    public function test_memory_below_a_php_hosting_accounts_floor_is_refused_with_one_message(string $ruleSet): void
    {
        $rules = $this->rules($ruleSet);

        $this->assertTrue($this->passes($ruleSet, 'memory_limit', 32));
        foreach ([31, 16, 6, 5, 0, -1] as $mb) {
            $errors = Validator::make(['memory_limit' => $mb], ['memory_limit' => $rules['memory_limit']])->errors();
            $this->assertSame(
                ["The memory limit must be at least 32 MB, the least a PHP hosting account runs its web server, PHP-FPM and Redis with ({$mb} MB requested)."],
                $errors->get('memory_limit'),
                "{$ruleSet} {$mb}"
            );
        }
    }

    public function test_a_create_makes_a_container_project_when_it_names_dind_or_a_repository(): void
    {
        $this->assertTrue(NewProjectRules::createsContainer(['template' => 'dind']));
        $this->assertTrue(NewProjectRules::createsContainer(['git_repo' => 'github.com/o/r']));
        $this->assertFalse(NewProjectRules::createsContainer(['template' => 'default', 'git_repo' => ' ']));
        $this->assertFalse(NewProjectRules::createsContainer([]));
    }

    /** @return array<string, array{string}> */
    public static function everyRuleSet(): array
    {
        return ['create' => ['create'], 'update' => ['update']];
    }

    /** @return list<string> */
    private static function limitsBut(string $except): array
    {
        return array_values(array_diff(ResourceLimit::keys(), [$except]));
    }

    private function passes(string $ruleSet, string $key, mixed $value): bool
    {
        $rules = $this->rules($ruleSet);

        return Validator::make([$key => $value], [$key => $rules[$key]])->passes();
    }

    /** @return array<string, mixed> */
    private function rules(string $ruleSet): array
    {
        return $ruleSet === 'create'
            ? NewProjectRules::rules('name', null, false)
            : (new UserUpdateRequest)->rules();
    }
}
