<?php

namespace Tests\Unit\System\Project\Deployment;

use App\System\Project\Deployment\RecipeAttempt;
use PHPUnit\Framework\TestCase;

/** A failed recipe is named by the line that says why, not by whatever its output ended with. */
class RecipeAttemptReasonTest extends TestCase
{
    public function test_a_node_error_is_named_by_its_message_not_its_closing_brace(): void
    {
        $attempt = RecipeAttempt::run(static fn (): never => throw new \RuntimeException(implode("\n", [
            "Error: EACCES: permission denied, unlink '/app/.next/server/route-cache/APP_PAGE/228f/r1.html'",
            '    at async unlink (node:internal/fs/promises:1065:10) {',
            '  errno: -13,',
            "  code: 'EACCES',",
            "  syscall: 'unlink'",
            '}',
        ])));

        $this->assertSame("Error: EACCES: permission denied, unlink '/app/.next/server/route-cache/APP_PAGE/228f/r1.html'", $attempt->reason());
    }

    public function test_output_that_announces_no_cause_is_named_by_its_last_line(): void
    {
        $attempt = RecipeAttempt::run(static fn (): array => ['stdout' => '', 'stderr' => "added 12 packages\nsomething went sideways", 'exit_code' => 1]);

        $this->assertSame('something went sideways', $attempt->reason());
    }
}
