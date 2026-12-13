<?php

namespace Tests\Unit\Rules;

use App\Rules\EnvVarKeys;
use PHPUnit\Framework\TestCase;

class EnvVarKeysTest extends TestCase
{
    /** @return list<string> */
    private static function failures(mixed $value, ?EnvVarKeys $rule = null, string $attribute = 'env_vars'): array
    {
        $failures = [];
        ($rule ?? new EnvVarKeys)->validate($attribute, $value, function (string $message) use (&$failures): void {
            $failures[] = $message;
        });

        return $failures;
    }

    /** A list's index 0 was named as the bad variable name, which sent the caller looking for a variable called 0. */
    public function test_a_list_is_refused_as_a_list_and_not_as_the_name_0(): void
    {
        $rule = new EnvVarKeys;
        $failures = self::failures(['APP_ENV=production', 'TOKEN=s3cr3t'], $rule);

        $this->assertSame(
            ['env_vars was sent as a list of 2 entries, but it must be an object that maps each name to its value, such as {"APP_ENV": "production"}.'],
            $failures,
        );
        $this->assertStringNotContainsString('s3cr3t', $failures[0], 'an entry may carry a value');
        $this->assertSame('env_vars', $rule->problem()['field'] ?? null);
        $this->assertSame('env_vars_invalid_key', $rule->problem()['code'] ?? null);
    }

    public function test_a_list_is_named_by_the_field_the_caller_sent(): void
    {
        $failures = self::failures(['A=1'], attribute: 'build.env_vars');

        $this->assertSame(
            ['build.env_vars was sent as a list of 1 entry, but it must be an object that maps each name to its value, such as {"APP_ENV": "production"}.'],
            $failures,
        );
    }

    public function test_a_bad_name_in_a_map_is_still_named(): void
    {
        $this->assertSame(
            ["'1BAD' is not a valid environment variable name. A name is ".EnvVarKeys::EXPECTED.'.'],
            self::failures(['OK' => 'x', '1BAD' => 'y']),
        );
        $this->assertSame(
            ["'7' is not a valid environment variable name. A name is ".EnvVarKeys::EXPECTED.'.'],
            self::failures([7 => 'x', 'OK' => 'y']),
        );
    }

    public function test_a_map_and_an_empty_map_pass(): void
    {
        $this->assertSame([], self::failures(['APP_ENV' => 'production', '_X1' => null]));
        $this->assertSame([], self::failures([]));
        $this->assertSame([], self::failures('not an array'));
    }
}
