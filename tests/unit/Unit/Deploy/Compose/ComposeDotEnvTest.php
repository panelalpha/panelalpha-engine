<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeDotEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each expectation is what `docker compose config` (v5.8) interpolated from the same file. */
class ComposeDotEnvTest extends TestCase
{
    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function files(): array
    {
        return [
            'an assignment' => ["X=/v\n", ['X' => '/v']],
            'spaces around the sign' => ["X = /v \n", ['X' => '/v']],
            'a colon' => ["X: /v\n", ['X' => '/v']],
            'a colon with no space' => ["X:/v\n", ['X' => '/v']],
            'an export' => ["export X=/v\n", ['X' => '/v']],
            'the last of two' => ["X=a\nX=b\n", ['X' => 'b']],
            'the last one empty' => ["X=a\nX=\n", ['X' => '']],
            'a comment after the value' => ["X=a #b\nY=a#b\n", ['X' => 'a', 'Y' => 'a#b']],
            'comments and blank lines' => ["# X=a\n\n  \nY=b\n", ['Y' => 'b']],
            'a second variable after a quote' => ["X='a' Y=/v\n", ['X' => 'a', 'Y' => '/v']],
            'a second variable after a quote that spans lines' => ["X=\"a\nb\" Y=/v\n", ['X' => "a\nb", 'Y' => '/v']],
            'a quote in a quote' => ["X='it\\'s'\nY=\"a\\\"b\"\n", ['X' => "it's", 'Y' => 'a"b']],
            'escapes in double quotes' => ["X=\"a\\tb\\\\\"\n", ['X' => "a\tb\\"]],
            'no escapes in single quotes' => ["X='a\\tb'\n", ['X' => 'a\\tb']],
            'an octal escape' => ["X=\"\\0057v\"\n", ['X' => '/v']],
            'octal that is no character' => ["X=\"\\0400\\08\\x2f\"\n", ['X' => '\\400\\8\\x2f']],
            'a name with no value' => ["X\nY=/v\n", ['Y' => '/v']],
            'a byte order mark' => ["\xEF\xBB\xBFX=/v\n", ['X' => '/v']],
            'windows line ends' => ["X=/v\r\nY=\"b\"\r\n", ['X' => '/v', 'Y' => 'b']],
            'no newline at the end' => ['X=/v', ['X' => '/v']],
            'a variable in the value' => ["X=\${Y}/v\n", ['X' => '${Y}/v']],
            'nothing' => ['', []],
        ];
    }

    /** @param  array<string, string>  $variables */
    #[DataProvider('files')]
    public function test_an_env_file_is_read_as_compose_reads_it(string $contents, array $variables): void
    {
        $this->assertSame($variables, ComposeDotEnv::variables($contents));
    }

    public function test_a_line_compose_refuses_does_not_hide_the_ones_after_it(): void
    {
        $this->assertSame(['Y' => '/v'], ComposeDotEnv::variables("X='never closed\nY=/v\n"));
        $this->assertSame(['Y' => '/v'], ComposeDotEnv::variables("a b=c\nY=/v\n"));
    }
}
