<?php

namespace Tests\Unit\Rules;

use App\Rules\EnvVarValues;
use PHPUnit\Framework\TestCase;

class EnvVarValuesTest extends TestCase
{
    /** @return list<string> */
    private static function failures(mixed $value, ?EnvVarValues $rule = null): array
    {
        $failures = [];
        ($rule ?? new EnvVarValues)->validate('env_vars', $value, function (string $message) use (&$failures): void {
            $failures[] = $message;
        });

        return $failures;
    }

    public function test_a_value_with_a_nul_byte_is_refused_naming_its_key_and_not_its_value(): void
    {
        $rule = new EnvVarValues;
        $failures = self::failures(['OK' => 'fine', 'X' => "a\0secret"], $rule);

        $this->assertCount(1, $failures);
        $this->assertStringContainsString('X', $failures[0]);
        $this->assertStringNotContainsString('secret', $failures[0]);
        $this->assertSame('env_vars.X', $rule->problem()['field'] ?? null);
        $this->assertSame(EnvVarValues::CODE, $rule->problem()['code'] ?? null);
    }

    public function test_plain_multi_line_and_null_values_pass(): void
    {
        $this->assertSame([], self::failures(['A' => 'x', 'PEM' => "-----BEGIN-----\nabc\n-----END-----", 'GONE' => null]));
        $this->assertSame([], self::failures('not an array'));
    }
}
