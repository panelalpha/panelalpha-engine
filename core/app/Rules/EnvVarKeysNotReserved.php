<?php

namespace App\Rules;

use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\Lib\Project\ApiAccess;
use Closure;

/**
 * The names the engine delivers itself, which an account's `env_vars` may not carry: the container's value is
 * what reaches the engine's API, and the account cannot know the engine's token.
 *
 * The same goes for the rest of {@see ComposeEnvironment::isReserved()} (`HOST`, `HOSTNAME`, `PORT` and the
 * `PA_` prefix), which would reach the app through the service's `.env`, and for the image's search path ({@see
 * ComposeEnvironment::ACCOUNT_RESERVED}): a `PATH` there replaces the image's and the container cannot start.
 * An empty value still removes one a project already stores, and a stored value may come back with the rest of
 * the map from a caller that read it first; a deploy leaves it out either way.
 */
final class EnvVarKeysNotReserved implements ProblemRule
{
    use RaisesProblem;

    public const CODE = 'env_vars_reserved';

    public const EXPECTED = 'a name the engine does not set itself';

    /** @param  array<string, string>  $stored  the env vars the project already has */
    public function __construct(private readonly array $stored = []) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach (ApiAccess::ENV_KEYS as $reserved) {
            if (! array_key_exists($reserved, $value)) {
                continue;
            }

            $this->reject([
                'field' => $attribute,
                'code' => self::CODE,
                'message' => "{$reserved} is the engine's own variable, set for a project it allows "
                    ."to use its API. A project's env_vars may not carry it.",
                'expected' => self::EXPECTED,
            ], $fail);

            return;
        }

        foreach ($value as $name => $entry) {
            $name = (string) $name;
            if (! ComposeEnvironment::isReserved($name) || ! $this->isNewValue($name, $entry)) {
                continue;
            }

            $this->reject([
                'field' => $attribute.'.'.$name,
                'code' => self::CODE,
                'message' => "{$name} is a name the engine sets itself: ".self::reservedReason($name)
                    .' Send it empty to remove a stored one.',
                'expected' => self::EXPECTED,
            ], $fail);

            return;
        }

        foreach (ComposeEnvironment::ACCOUNT_RESERVED as $reserved) {
            $entry = $value[$reserved] ?? null;
            if (! $this->isNewValue($reserved, $entry)) {
                continue;
            }

            $this->reject([
                'field' => $attribute.'.'.$reserved,
                'code' => self::CODE,
                'message' => "{$reserved} is the image's own search path: set here it would replace the image's, "
                    .'and the container could not find its own commands. Send it empty to remove a stored one.',
                'expected' => self::EXPECTED,
            ], $fail);

            return;
        }
    }

    /** An empty value removes a stored one, and the stored value itself may come back with the rest of the map. */
    private function isNewValue(string $name, mixed $entry): bool
    {
        return is_string($entry) && ! in_array($entry, ['', $this->stored[$name] ?? ''], true);
    }

    private static function reservedReason(string $name): string
    {
        return str_starts_with($name, ComposeEnvironment::RESERVED_PREFIX)
            ? 'the '.ComposeEnvironment::RESERVED_PREFIX.' prefix is the engine\'s own, for what it hands the application.'
            : 'it says where the application is published and probed, so set here it would point the engine at nothing.';
    }
}
