<?php

namespace App\Rules;

use Closure;

/**
 * The names an env_vars map may carry: the grammar every `.env` reader,
 * shell and compose file accepts, so a name cannot spell a second line.
 */
final class EnvVarKeys implements ProblemRule
{
    use RaisesProblem;

    /** The longest name: a value is capped at 8192 bytes and a map at 200 names, a name was not capped at all. */
    public const MAX_LENGTH = 128;

    /** `\A`/`\z`: `$` also matches before a final newline, which a name may not hide behind. */
    public const PATTERN = '^[A-Za-z_][A-Za-z0-9_]{0,127}$';

    public const EXPECTED = 'a name of at most 128 letters, digits and underscores, starting with a letter or an underscore';

    public const EXAMPLES = ['APP_ENV', 'DATABASE_URL', 'MY_FLAG'];

    public static function isValid(string $key): bool
    {
        return preg_match('/\A'.self::PATTERN.'\z/', $key) === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        if ($this->rejectsList($attribute, $value, $fail)) {
            return;
        }

        foreach (array_keys($value) as $key) {
            if (is_string($key) && self::isValid($key)) {
                continue;
            }
            $shown = is_scalar($key) ? (string) $key : gettype($key);

            $this->reject([
                'field' => $attribute,
                'code' => $attribute.'_invalid_key',
                'message' => "'{$shown}' is not a valid environment variable name. A name is ".self::EXPECTED.'.',
                'expected' => self::EXPECTED,
                'pattern' => self::PATTERN,
                'examples' => self::EXAMPLES,
            ], $fail);

            return;
        }
    }

    /**
     * A JSON list decodes to keys 0, 1, ...; naming '0' as the bad name hides that the shape is wrong. The entries are
     * not quoted: a "NAME=value" entry may carry a secret.
     *
     * @param  array<mixed>  $value
     */
    private function rejectsList(string $attribute, array $value, Closure $fail): bool
    {
        if ($value === [] || ! array_is_list($value)) {
            return false;
        }
        $entries = count($value) === 1 ? '1 entry' : count($value).' entries';
        $this->reject([
            'field' => $attribute,
            'code' => $attribute.'_invalid_key',
            'message' => "{$attribute} was sent as a list of {$entries}, but it must be an object that maps each name to its value, "
                .'such as {"APP_ENV": "production"}.',
            'expected' => self::EXPECTED,
            'pattern' => self::PATTERN,
            'examples' => self::EXAMPLES,
        ], $fail);

        return true;
    }
}
