<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An optional command is joined into one shell line with the commands around it, and only its own failure is tolerated.
 */
class PlatformCommandTolerantRunTest extends TestCase
{
    /** @return array<string, array{0: string, 1: int}> */
    public static function joins(): array
    {
        return [
            'a failed install before it still fails' => ['false && %s', 1],
            'its own failure is tolerated' => ['true && %s', 0],
            'a failed step after it still fails' => ['%s && false', 1],
        ];
    }

    #[DataProvider('joins')]
    public function test_an_optional_command_tolerates_only_its_own_failure(string $line, int $exitCode): void
    {
        $optional = PlatformCommand::fromArray(['run' => 'false', 'stage' => 'build', 'optional' => true], 'm', 0);

        exec('sh -c '.escapeshellarg(sprintf($line, $optional->tolerantRun($optional->run))), $output, $status);

        $this->assertSame($exitCode, $status);
    }

    public function test_a_required_command_is_left_as_written(): void
    {
        $required = PlatformCommand::fromArray(['run' => 'make', 'stage' => 'build'], 'm', 0);

        $this->assertSame('make', $required->tolerantRun($required->run));
    }
}
