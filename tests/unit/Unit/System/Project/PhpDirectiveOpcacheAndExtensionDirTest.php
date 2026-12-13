<?php

namespace Tests\Unit\System\Project;

use App\System\Project\PhpDirectiveValues;
use PHPUnit\Framework\TestCase;

/**
 * opcache.memory_consumption below what PHP can start with ("Insufficient shared memory for interned strings buffer")
 * or silently ignores is refused, and so is an extension_dir that would stop PHP loading the extensions it ships with.
 */
class PhpDirectiveOpcacheAndExtensionDirTest extends TestCase
{
    public function test_an_opcache_memory_with_no_room_beside_the_default_interned_strings_buffer_is_refused(): void
    {
        foreach (['0', '4', '8', '15'] as $value) {
            $problems = PhpDirectiveValues::opcacheMemoryProblems(['opcache.memory_consumption' => $value], []);

            $this->assertSame(['settings.opcache.memory_consumption'], array_keys($problems), $value);
            $this->assertStringContainsString('at least 16 MB', $problems['settings.opcache.memory_consumption'], $value);
        }
    }

    public function test_an_opcache_memory_with_room_is_accepted(): void
    {
        foreach (['16', '32', '128', '1024'] as $value) {
            $this->assertSame([], PhpDirectiveValues::opcacheMemoryProblems(['opcache.memory_consumption' => $value], []), $value);
        }
        $this->assertSame([], PhpDirectiveValues::opcacheMemoryProblems(['memory_limit' => '256M'], []), 'no opcache directive, nothing to check');
    }

    public function test_the_room_follows_the_interned_strings_buffer_set_beside_it(): void
    {
        $problems = PhpDirectiveValues::opcacheMemoryProblems(
            ['opcache.memory_consumption' => '32', 'opcache.interned_strings_buffer' => '32'],
            [],
        );
        $this->assertStringContainsString('at least 40 MB', $problems['settings.opcache.memory_consumption'] ?? '');

        $alone = PhpDirectiveValues::opcacheMemoryProblems(['opcache.interned_strings_buffer' => '124'], []);
        $this->assertSame(['settings.opcache.interned_strings_buffer'], array_keys($alone), 'the default 128 MB has no room for it');

        $this->assertSame([], PhpDirectiveValues::opcacheMemoryProblems(['opcache.interned_strings_buffer' => '16'], []));
    }

    public function test_a_stored_pair_and_a_set_that_turns_opcache_off_are_left_alone(): void
    {
        $this->assertSame([], PhpDirectiveValues::opcacheMemoryProblems(
            ['opcache.memory_consumption' => '8'],
            ['opcache.memory_consumption' => '8'],
        ));
        $this->assertSame([], PhpDirectiveValues::opcacheMemoryProblems(
            ['opcache.memory_consumption' => '8', 'opcache.enable' => 'Off'],
            [],
        ));
    }

    public function test_extension_dir_is_refused(): void
    {
        $problem = PhpDirectiveValues::problem('extension_dir', 'redis.so');

        $this->assertNotNull($problem);
        $this->assertStringStartsWith('extension_dir is set by the engine', $problem);
    }
}
