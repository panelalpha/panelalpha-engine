<?php

namespace Tests\Integration\System\Project\Dind\Generation;

use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\System\Project\Dind\Generation\GenerationState;
use Tests\TestCase;

/**
 * A failed write of the generation state keeps the write's own reason ("No space left on device") in its message, so
 * the user and the deploy's full-disk explanation can see it.
 *
 * A full disk cannot be made here; a file where the account's state directory belongs fails the same write, also as
 * root ("Not a directory" or "No such file or directory", depending on the call), and its reason has to reach the
 * message the same way.
 */
class GenerationStateWriteFailureTest extends TestCase
{
    private string $username = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->username = 'genfail-'.bin2hex(random_bytes(6));
        @mkdir(DeployLogPaths::base(), 0755, true);
        file_put_contents(DeployLogPaths::userDir($this->username), 'not a directory');
    }

    protected function tearDown(): void
    {
        @unlink(DeployLogPaths::userDir($this->username));
        parent::tearDown();
    }

    public function test_a_failed_write_says_why(): void
    {
        try {
            (new GenerationState($this->username))->put(GenerationState::NEXT, ['deploy' => 'd1']);
            $this->fail('the write cannot have succeeded');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith("Could not write the generation state of {$this->username}: ", $e->getMessage());
            // The OS reason follows the message. PHP names it after its own "Failed to open stream: " prefix, and which
            // reason a file in place of the directory gives depends on the call that hits it first.
            $this->assertMatchesRegularExpression('~: .*(Not a directory|No such file or directory)~', $e->getMessage());
            $this->assertStringNotContainsString(DeployLogPaths::base(), $e->getMessage(), 'the path PHP names stays out');
        }
    }
}
