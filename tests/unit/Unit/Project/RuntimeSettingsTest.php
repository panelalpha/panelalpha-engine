<?php

namespace Tests\Unit\Project;

use App\Lib\Project\RuntimeSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

class RuntimeSettingsTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function unset(): array
    {
        return ['null' => [null], 'empty' => [''], 'not a string' => [['pm' => 'static']], 'zero' => [0]];
    }

    #[DataProvider('unset')]
    public function test_nothing_usable_stored_gives_the_defaults(mixed $raw): void
    {
        $this->assertSame('dynamic', RuntimeSettings::phpFpmPool($raw)['pm']);
        $this->assertSame(['PHP_LSAPI_CHILDREN' => '35', 'PHP_LSAPI_MAX_REQUESTS' => '5000'], RuntimeSettings::lsphp($raw));
        $this->assertSame('128mb', RuntimeSettings::redis($raw)['maxmemory']);
    }

    public function test_php_fpm_takes_valid_values_keeps_unknown_keys_and_ignores_bad_ones(): void
    {
        $settings = RuntimeSettings::phpFpmPool("pm = static\npm.max_children = 20\npm.max_requests = lots\nrequest_terminate_timeout = 30s\nno separator");

        $this->assertSame('static', $settings['pm']);
        $this->assertSame('20', $settings['pm.max_children']);
        $this->assertSame('0', $settings['pm.max_requests'], 'not an int, default kept');
        $this->assertSame('30s', $settings['request_terminate_timeout'], 'unknown keys pass through');
        $this->assertCount(7, $settings);
    }

    /** A pool stored before these were refused would still set the socket's owner and mode at the next php-fpm start. */
    public function test_php_fpm_drops_the_names_the_engine_sets_for_the_pool(): void
    {
        $settings = RuntimeSettings::phpFpmPool("listen.mode = 0600\nlisten.owner = nobody\nListen.Group = nogroup\nlisten = /tmp/x.sock\nuser = root\npm.max_children = 9");

        $this->assertSame('9', $settings['pm.max_children']);
        foreach (['listen.mode', 'listen.owner', 'Listen.Group', 'listen', 'user'] as $name) {
            $this->assertArrayNotHasKey($name, $settings);
        }
    }

    public function test_php_fpm_refuses_an_unknown_process_manager(): void
    {
        $this->assertSame('dynamic', RuntimeSettings::phpFpmPool('pm = forking')['pm']);
    }

    public function test_php_fpm_needs_spaces_around_the_equals_sign(): void
    {
        $this->assertSame('dynamic', RuntimeSettings::phpFpmPool('pm=static')['pm']);
    }

    /** A stored count php-fpm refuses would stop the pool at the next rebuild; the default goes in instead. */
    public function test_php_fpm_falls_back_to_the_default_for_a_count_below_what_php_fpm_takes(): void
    {
        $settings = RuntimeSettings::phpFpmPool("pm.max_children = -3\npm.start_servers = -1\npm.min_spare_servers = 0\npm.max_spare_servers = -9\npm.max_requests = -1");

        $this->assertSame('5', $settings['pm.max_children']);
        $this->assertSame('2', $settings['pm.start_servers']);
        $this->assertSame('1', $settings['pm.min_spare_servers']);
        $this->assertSame('3', $settings['pm.max_spare_servers']);
        $this->assertSame('0', $settings['pm.max_requests']);
    }

    /** @return array<string, array{string, string}> */
    public static function poolsPhpFpmRefuses(): array
    {
        return [
            'negative children' => ["pm = dynamic\npm.max_children = -3", 'pm.max_children = -3'],
            'no children' => ['pm.max_children = 0', 'pm.max_children = 0'],
            'unknown manager' => ['pm = bogus', 'pm = bogus'],
            'negative spare' => ['pm.min_spare_servers = -9', 'pm.min_spare_servers = -9'],
            'negative max requests' => ['pm.max_requests = -1', 'pm.max_requests = -1'],
            'not a number' => ['pm.max_children = lots', 'pm.max_children = lots'],
            'spare above children' => ['pm.max_children = 2', 'pm.max_children (2)'],
            'max spare below min spare' => ["pm.max_children = 10\npm.min_spare_servers = 4\npm.max_spare_servers = 3", 'pm.min_spare_servers (4)'],
            'start above max spare' => ["pm.start_servers = 4\npm.max_spare_servers = 3", 'pm.start_servers (4)'],
            'start below min spare' => ["pm.max_children = 10\npm.start_servers = 1\npm.min_spare_servers = 2\npm.max_spare_servers = 4", 'pm.start_servers (1)'],
        ];
    }

    #[DataProvider('poolsPhpFpmRefuses')]
    public function test_a_pool_php_fpm_refuses_is_a_problem_naming_the_value(string $raw, string $named): void
    {
        $problem = RuntimeSettings::phpFpmPoolProblem($raw);

        $this->assertNotNull($problem);
        $this->assertStringContainsString($named, $problem);
    }

    /** @return array<string, array{mixed}> */
    public static function poolsPhpFpmStarts(): array
    {
        return [
            'nothing stored' => [null],
            'empty' => [''],
            'the defaults' => ['pm = dynamic'],
            'more children' => ['pm.max_children = 8'],
            'static' => ["pm = static\npm.max_children = 1"],
            'ondemand ignores spares' => ["pm = ondemand\npm.max_children = 2"],
            'start picked by php-fpm' => ["pm.max_children = 20\npm.start_servers = 0\npm.min_spare_servers = 2\npm.max_spare_servers = 6"],
            'other keys' => ["pm.max_children = 8\nphp_admin_value[memory_limit] = 256M\n# a comment"],
        ];
    }

    #[DataProvider('poolsPhpFpmStarts')]
    public function test_a_pool_php_fpm_starts_has_no_problem(mixed $raw): void
    {
        $this->assertNull(RuntimeSettings::phpFpmPoolProblem($raw));
    }

    public function test_lsphp_reads_key_equals_value(): void
    {
        $this->assertSame(
            ['PHP_LSAPI_CHILDREN' => '10', 'PHP_LSAPI_MAX_REQUESTS' => '5000', 'EXTRA' => 'x'],
            RuntimeSettings::lsphp("PHP_LSAPI_CHILDREN=10\nPHP_LSAPI_MAX_REQUESTS=often\nEXTRA=x")
        );
    }

    public function test_lsphp_skips_comments_and_trims_names_and_values(): void
    {
        $this->assertSame(
            ['PHP_LSAPI_CHILDREN' => '10', 'EXTRA' => 'x y', 'PHP_LSAPI_MAX_REQUESTS' => '5000'],
            RuntimeSettings::lsphp("# a comment=1\n PHP_LSAPI_CHILDREN = 10 \nEXTRA= x y")
        );
    }

    public function test_redis_keeps_only_allowed_keys_with_valid_values(): void
    {
        $settings = RuntimeSettings::redis("maxmemory 256mb\nmaxmemory-policy volatile-ttl\nhz five\nactivedefrag yes\nlazyfree-lazy-expire maybe\nsave 900 1\nbind ".TestNetwork::ANY);

        $this->assertSame('256mb', $settings['maxmemory']);
        $this->assertSame('volatile-ttl', $settings['maxmemory-policy']);
        $this->assertSame('10', $settings['hz'], 'not an int, default kept');
        $this->assertSame('no', $settings['activedefrag'], 'the bundled Redis does not start with yes, default kept');
        $this->assertSame('no', $settings['lazyfree-lazy-expire'], 'not yes/no, default kept');
        $this->assertSame('900 1', $settings['save'], 'the value is everything after the first space');
        $this->assertArrayNotHasKey('bind', $settings);
    }

    public function test_redis_refuses_an_unknown_eviction_policy(): void
    {
        $this->assertSame('allkeys-lru', RuntimeSettings::redis('maxmemory-policy evict-everything')['maxmemory-policy']);
    }
}
