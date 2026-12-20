<?php

namespace App\Rules;

use App\Lib\Project\RuntimeSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The free-form php-fpm pool and lsphp settings, one `name<separator>value` per line, as the project's PHP is
 * provisioned with them. Lines are rendered as written into the pool or LiteSpeed config, so an unusable one, or one
 * without the separator, is refused here rather than stopping the project's PHP at a later rebuild. Names the engine
 * sets itself are refused.
 */
final class RuntimeSettingsLines implements ValidationRule
{
    /**
     * @param  list<string>  $reserved
     * @param  ?Closure(string, string): ?string  $settingProblem  why the runtime refuses a setting's name or value
     */
    private function __construct(
        private readonly string $separator,
        private readonly string $namePattern,
        private readonly string $refusedInValue,
        private readonly string $example,
        private readonly array $reserved,
        private readonly ?Closure $settingProblem = null,
    ) {}

    public static function fpmPool(): self
    {
        return new self(' = ', '/^[a-z][a-z0-9_.]*(\[[A-Za-z0-9_.\-]+\])?$/', '/[\x00-\x1F\x7F]/', 'pm.max_children = 8', RuntimeSettings::FPM_RESERVED,
            RuntimeSettings::fpmPoolLineProblem(...));
    }

    /** Rendered into LiteSpeed's XML config: no markup either. */
    public static function lsphp(): self
    {
        return new self('=', '/^[A-Za-z_][A-Za-z0-9_]*$/', '/[\x00-\x1F\x7F<>"&]/', 'PHP_LSAPI_CHILDREN=35', []);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        foreach (explode("\n", trim($value)) as $i => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            $problem = $this->problem($line);
            if ($problem !== null) {
                $fail('Line '.($i + 1)." of the :attribute ({$line}) {$problem}");

                return;
            }
        }
    }

    private function problem(string $line): ?string
    {
        $parts = explode($this->separator, $line, 2);
        if (count($parts) < 2) {
            return "is not a setting: write one `name{$this->separator}value` per line, for example {$this->example}.";
        }
        $name = trim($parts[0]);
        $value = trim($parts[1]);
        if (preg_match($this->namePattern, $name) !== 1) {
            return "names no setting: \"{$name}\" is not a setting name, for example {$this->example}.";
        }
        if (in_array(strtolower($name), $this->reserved, true)) {
            return "sets \"{$name}\", which the engine sets itself for the project.";
        }
        if ($value === '' || preg_match($this->refusedInValue, $value) === 1) {
            return 'has no usable value: it needs one, without control characters or markup.';
        }

        return $this->settingProblem === null ? null : ($this->settingProblem)($name, $value);
    }
}
