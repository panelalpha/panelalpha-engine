<?php

namespace App\Http\Requests\Concerns;

/**
 * TrimStrings and ConvertEmptyStringsToNull run for a REST request only: an MCP tool dispatches to the router without
 * them, and the rules skip a `""` instead of refusing it. The named fields are trimmed and a blank one made null here,
 * so both callers give the rules, and the database, the same value.
 */
trait BlanksAsRestSendsThem
{
    /** A value holding a NUL is left for the rules to refuse, as TrimStrings leaves it. */
    protected function blanksAsRestSendsThem(string ...$fields): void
    {
        $normalized = [];
        foreach ($fields as $field) {
            $value = $this->input($field);
            if (is_string($value) && ! str_contains($value, "\0")) {
                $trimmed = trim($value);
                $normalized[$field] = $trimmed === '' ? null : $trimmed;
            }
        }
        $this->merge($normalized);
    }
}
