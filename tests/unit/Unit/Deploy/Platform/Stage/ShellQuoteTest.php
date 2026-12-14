<?php

namespace Tests\Unit\Deploy\Platform\Stage;

use App\Lib\Deploy\Platform\Stage\ShellQuote;
use PHPUnit\Framework\TestCase;

/**
 * Single-quoting for the entrypoint. Interpolated values come from a manifest or a project's package.json and run as
 * the container's PID 1; a value that closes its own quote becomes a command.
 */
class ShellQuoteTest extends TestCase
{
    public function test_an_ordinary_value_is_wrapped(): void
    {
        $this->assertSame("'npm run build'", ShellQuote::of('npm run build'));
    }

    public function test_a_value_containing_a_quote_cannot_escape_it(): void
    {
        // The standard sh idiom: close, escaped quote, reopen. The result is
        // still one argument.
        $this->assertSame("'it'\\''s'", ShellQuote::of("it's"));
    }

    public function test_an_empty_value_is_still_an_argument(): void
    {
        $this->assertSame("''", ShellQuote::of(''));
    }
}
