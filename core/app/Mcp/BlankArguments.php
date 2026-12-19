<?php

namespace App\Mcp;

use App\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Str;

/**
 * Tool input as TrimStrings and ConvertEmptyStringsToNull leave a REST request's: strings trimmed, and a blank one
 * null. Laravel's rules skip a `""` or whitespace value rather than refuse it, so without this a blank passes
 * `integer`, `array` or `string` and is used as 0 or stored as an empty name.
 */
final class BlankArguments
{
    /**
     * A string holding a NUL is left as it is, as TrimStrings leaves it, so a rule refuses it instead of storing it cut.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public static function asNull(array $arguments): array
    {
        foreach ($arguments as $key => $value) {
            if (is_array($value)) {
                $arguments[$key] = self::asNull($value);
            } elseif (is_string($value) && ! str_contains($value, "\0")) {
                $trimmed = Str::trim($value);
                $arguments[$key] = $trimmed === '' ? null : $trimmed;
            }
        }

        return $arguments;
    }

    /**
     * A request built in-process, passed through the global middleware themselves, which the router does not run:
     * they know the fields and routes that keep a blank or its whitespace.
     */
    public static function inRequest(HttpRequest $request): HttpRequest
    {
        foreach ([TrimStrings::class, ConvertEmptyStringsToNull::class] as $middleware) {
            app($middleware)->handle($request, static fn (HttpRequest $passed): HttpRequest => $passed);
        }

        return $request;
    }
}
