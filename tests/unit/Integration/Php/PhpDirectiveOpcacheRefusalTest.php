<?php

namespace Tests\Integration\Php;

use App\System\Project\PhpDirectiveValues;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** The check a php.ini save goes through ({@see PhpDirectiveValues::refuseUnreadable()}) refuses both as 422 fields. */
class PhpDirectiveOpcacheRefusalTest extends TestCase
{
    public function test_a_save_with_too_little_opcache_memory_is_refused(): void
    {
        try {
            PhpDirectiveValues::refuseUnreadable(['opcache.memory_consumption' => '8']);
            $this->fail('opcache.memory_consumption 8 was accepted');
        } catch (ValidationException $e) {
            $this->assertSame(['settings.opcache.memory_consumption'], array_keys($e->errors()));
        }
    }

    public function test_a_save_with_extension_dir_is_refused(): void
    {
        try {
            PhpDirectiveValues::refuseUnreadable(['extension_dir' => 'redis.so', 'memory_limit' => '256M']);
            $this->fail('extension_dir was accepted');
        } catch (ValidationException $e) {
            $this->assertSame(['settings.extension_dir'], array_keys($e->errors()));
        }
    }

    public function test_a_save_with_room_for_opcache_still_saves(): void
    {
        PhpDirectiveValues::refuseUnreadable(['opcache.memory_consumption' => '64', 'opcache.interned_strings_buffer' => '16']);

        $this->addToAssertionCount(1);
    }
}
