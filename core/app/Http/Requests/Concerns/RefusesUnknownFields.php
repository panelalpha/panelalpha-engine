<?php

namespace App\Http\Requests\Concerns;

use App\Exceptions\ProblemException;

/**
 * A body key the request has no rule for is refused with `unknown_field`,
 * naming it, rather than dropped by validated() without a word.
 */
trait RefusesUnknownFields
{
    use RefusesBodyThatIsNoObject;

    protected function refuseUnknownFields(): void
    {
        $this->refuseBodyThatIsNoObject();

        $unknown = array_values(array_diff(array_keys($this->all()), $this->bodyFields()));
        if ($unknown === []) {
            return;
        }

        throw ProblemException::of(array_map(
            static fn (string|int $key): array => [
                'field' => (string) $key,
                'code' => 'unknown_field',
                'message' => "`{$key}` is not a field of this body.",
            ],
            $unknown
        ));
    }

    /** @return list<string> the top-level keys the body takes */
    protected function bodyFields(): array
    {
        return array_keys($this->rules());
    }
}
