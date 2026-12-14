<?php

namespace Tests\Integration\Limits;

use App\Lib\Limits\ResourceLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResourceLimitTest extends TestCase
{
    public function test_the_table_covers_every_limit_the_model_stores(): void
    {
        $this->assertSame([
            'disk_space_limit',
            'memory_limit',
            'cpu_limit',
            'device_read_bps',
            'device_write_bps',
            'bandwidth_limit',
            'mysql_databases_limit',
            'pgsql_databases_limit',
            'ftp_accounts_limit',
            'sftp_accounts_limit',
            'addon_domains_limit',
            'subdomains_limit',
            'inodes_limit',
        ], ResourceLimit::keys());
    }

    public function test_keys_and_options_are_unique_and_spelled_consistently(): void
    {
        $keys = ResourceLimit::keys();
        $options = array_map(fn (ResourceLimit $l): string => $l->option, ResourceLimit::all());

        $this->assertSame($keys, array_unique($keys));
        $this->assertSame($options, array_unique($options));

        foreach (ResourceLimit::all() as $limit) {
            $this->assertSame(
                str_replace('_', '-', $limit->key),
                $limit->option,
                "{$limit->key} and --{$limit->option} must be the same name"
            );
        }
    }

    public function test_by_key_finds_a_limit_and_rejects_an_unknown_one(): void
    {
        $this->assertSame('cpu_limit', ResourceLimit::byKey('cpu_limit')->key);

        $this->expectException(\InvalidArgumentException::class);
        ResourceLimit::byKey('nope_limit');
    }

    public function test_read_returns_null_for_an_absent_or_null_value(): void
    {
        $limit = ResourceLimit::byKey('memory_limit');

        $this->assertNull($limit->read([]));
        $this->assertNull($limit->read(['memory_limit' => null]));
    }

    public function test_read_casts_to_the_declared_type(): void
    {
        $this->assertSame(512, ResourceLimit::byKey('memory_limit')->read(['memory_limit' => '512']));
        $this->assertSame(1.5, ResourceLimit::byKey('cpu_limit')->read(['cpu_limit' => '1.5']));
    }

    public function test_only_cpu_is_a_float(): void
    {
        foreach (ResourceLimit::all() as $limit) {
            $this->assertSame(
                $limit->key === 'cpu_limit',
                $limit->isFloat,
                "{$limit->key} float-ness"
            );
        }
    }

    #[DataProvider('everyLimit')]
    public function test_every_limit_stores_minus_one_as_unlimited(string $key): void
    {
        $limit = ResourceLimit::byKey($key);
        $expected = $limit->isFloat ? (float) ResourceLimit::UNLIMITED : ResourceLimit::UNLIMITED;

        $this->assertSame($expected, $limit->normalize('-1'));
        $this->assertSame($expected, $limit->normalize(-1));
        $this->assertSame($expected, $limit->normalize('-99'), 'clamped to UNLIMITED');
    }

    #[DataProvider('everyLimit')]
    public function test_every_limit_reads_minus_one_back_as_no_limit(string $key): void
    {
        $this->assertSame('no limit', ResourceLimit::byKey($key)->format(ResourceLimit::UNLIMITED));
        $this->assertSame('no limit', ResourceLimit::byKey($key)->format(null));
    }

    /** @return array<string, array{string}> */
    public static function everyLimit(): array
    {
        return array_combine(ResourceLimit::keys(), array_map(static fn (string $k): array => [$k], ResourceLimit::keys()));
    }

    public function test_a_fraction_of_a_cpu_below_zero_is_unlimited_not_a_negative_quota(): void
    {
        $this->assertSame(-1.0, ResourceLimit::byKey('cpu_limit')->normalize('-0.5'));
    }

    public function test_only_disk_space_starts_unlimited_on_a_new_project(): void
    {
        foreach (ResourceLimit::all() as $limit) {
            $this->assertSame($limit->key === 'disk_space_limit', $limit->startsUnlimited, $limit->key);
        }
    }

    public function test_enforced_drops_unset_and_unlimited_and_keeps_a_real_value(): void
    {
        $this->assertNull(ResourceLimit::enforced(null));
        $this->assertNull(ResourceLimit::enforced(-1));
        $this->assertNull(ResourceLimit::enforced(-1.0));
        $this->assertSame(0, ResourceLimit::enforced(0));
        $this->assertSame(1.5, ResourceLimit::enforced(1.5));
        $this->assertSame(1000, ResourceLimit::enforced(1000));
    }

    public function test_a_count_limit_is_reached_only_once_the_count_meets_it(): void
    {
        $this->assertNull(ResourceLimit::reached(null, 0), 'an unset limit never caps');
        $this->assertNull(ResourceLimit::reached(ResourceLimit::UNLIMITED, 0), 'unlimited never caps');
        $this->assertSame(0, ResourceLimit::reached(0, 0));
        $this->assertNull(ResourceLimit::reached(3, 2), 'room left');
        $this->assertSame(3, ResourceLimit::reached(3, 3));
        $this->assertSame(3, ResourceLimit::reached(3, 4), 'answered past the limit too');
    }

    /**
     * Every project has a memory limit, so it is the one limit the table
     * refuses to take a clearing value for.
     */
    public function test_memory_is_the_only_limit_that_cannot_be_cleared(): void
    {
        foreach (ResourceLimit::all() as $limit) {
            $this->assertSame(
                $limit->key === 'memory_limit',
                $limit->alwaysApplies,
                "{$limit->key} alwaysApplies"
            );
        }
    }

    public function test_a_non_positive_memory_limit_is_rejected(): void
    {
        $memory = ResourceLimit::byKey('memory_limit');

        $this->assertSame(
            'The memory limit is in MB and must be a positive number.',
            $memory->rejectionReason('-1')
        );
        $this->assertSame(
            'The memory limit is in MB and must be a positive number.',
            $memory->rejectionReason('0')
        );
        $this->assertNull($memory->rejectionReason('512'));
        $this->assertNull(ResourceLimit::byKey('bandwidth_limit')->rejectionReason('-1'));
    }

    /** A value below zero is either exactly UNLIMITED or refused; nothing between is stored. */
    public function test_a_negative_other_than_minus_one_is_refused_on_every_limit(): void
    {
        foreach (ResourceLimit::all() as $limit) {
            if ($limit->key !== 'memory_limit') {
                $this->assertNull($limit->rejectionReason(ResourceLimit::UNLIMITED), "{$limit->key} refused -1");
            }
            foreach (['-2', '-5', '-0.5', '-1.5', -99] as $raw) {
                $this->assertNotNull($limit->rejectionReason($raw), "{$limit->key} took {$raw}");
            }
        }

        $this->assertSame(
            'The cpu limit must be -1 for unlimited, or 0 or more.',
            ResourceLimit::byKey('cpu_limit')->rejectionReason('-2')
        );
        $this->assertSame(
            'The mysql databases limit must be -1 for unlimited, or 0 or more.',
            ResourceLimit::byKey('mysql_databases_limit')->rejectionReason('-2')
        );
    }

    public function test_a_disk_limit_of_zero_is_refused_and_other_zeros_are_not(): void
    {
        $this->assertSame(
            'The disk space limit must be -1 for unlimited, or 1 MB or more.',
            ResourceLimit::byKey('disk_space_limit')->rejectionReason('0')
        );
        $this->assertNull(ResourceLimit::byKey('disk_space_limit')->rejectionReason('1'));
        $this->assertNull(ResourceLimit::byKey('mysql_databases_limit')->rejectionReason('0'));
    }

    public function test_an_inodes_limit_of_zero_is_refused(): void
    {
        $this->assertSame(
            'The inodes limit must be -1 for unlimited, or 1 or more.',
            ResourceLimit::byKey('inodes_limit')->rejectionReason('0')
        );
        $this->assertNull(ResourceLimit::byKey('inodes_limit')->rejectionReason('1'));
        $this->assertNull(ResourceLimit::byKey('inodes_limit')->rejectionReason('-1'));
    }

    public function test_a_disk_limit_no_quota_can_carry_is_refused(): void
    {
        $disk = ResourceLimit::byKey('disk_space_limit');

        $this->assertNull($disk->rejectionReason((string) ResourceLimit::MAX_DISK_SPACE_MB));
        $this->assertSame(
            'The disk space limit may not be greater than '.ResourceLimit::MAX_DISK_SPACE_MB.' MB.',
            $disk->rejectionReason('999999999999999999')
        );
        $this->assertIsInt(ResourceLimit::MAX_DISK_SPACE_MB * 1024 * 1024);
    }

    public function test_an_inode_limit_setquota_cannot_parse_is_refused(): void
    {
        $inodes = ResourceLimit::byKey('inodes_limit');

        $this->assertNull($inodes->rejectionReason('1099511627776'));
        $this->assertSame('The inodes limit may not be greater than 1099511627776.', $inodes->rejectionReason('9223372036854775807'));
    }

    public function test_normalize_keeps_a_real_value(): void
    {
        $this->assertSame(2048, ResourceLimit::byKey('memory_limit')->normalize('2048'));
        $this->assertSame(0, ResourceLimit::byKey('inodes_limit')->normalize('0'));
        $this->assertSame(1.5, ResourceLimit::byKey('cpu_limit')->normalize('1.5'));
    }

    #[DataProvider('formatting')]
    public function test_format_reads_back_the_way_the_cli_printed_it(
        string $key,
        int|float|null $value,
        string $expected
    ): void {
        $this->assertSame($expected, ResourceLimit::byKey($key)->format($value));
    }

    /** @return array<string, array{string, int|float|null, string}> */
    public static function formatting(): array
    {
        return [
            'disk null' => ['disk_space_limit', null, 'no limit'],
            'disk -1' => ['disk_space_limit', -1, 'no limit'],
            'disk value' => ['disk_space_limit', 1024, '1024 MB'],
            'memory value' => ['memory_limit', 512, '512 MB'],
            'cpu null' => ['cpu_limit', null, 'no limit'],
            'cpu value' => ['cpu_limit', 1.5, '1.5 CPUs'],
            'read bps' => ['device_read_bps', 1000, '1000 bps'],
            'write bps' => ['device_write_bps', 1000, '1000 bps'],
            'bandwidth' => ['bandwidth_limit', 50, '50 MB'],
            'bare count' => ['mysql_databases_limit', 5, '5'],
            'bare count null' => ['ftp_accounts_limit', null, 'no limit'],
            'inodes' => ['inodes_limit', 900, '900'],
        ];
    }

    public function test_scaling_never_multiplies_unlimited_or_an_unset_limit(): void
    {
        $this->assertSame(10 * 1048576, ResourceLimit::scaled(10, 1048576));
        $this->assertSame(0, ResourceLimit::scaled(0, 1048576));
        $this->assertSame(ResourceLimit::UNLIMITED, ResourceLimit::scaled(-1, 1048576));
        $this->assertNull(ResourceLimit::scaled(null, 1048576));
    }

    public function test_rebuild_flags_match_what_the_runtime_bakes_in(): void
    {
        $needsRebuild = array_values(array_map(
            fn (ResourceLimit $l): string => $l->key,
            array_filter(ResourceLimit::all(), fn (ResourceLimit $l): bool => $l->needsRebuild)
        ));

        $this->assertSame([
            'disk_space_limit',
            'memory_limit',
            'cpu_limit',
            'device_read_bps',
            'device_write_bps',
            'inodes_limit',
        ], $needsRebuild);
    }
}
