<?php

namespace App\Http\Middleware;

use App\Rules\NoNulByte;
use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
        // A site password's username is checked as sent, as MCP already has it: trimmed, a blank one became no username.
        'site_username',
        // Delivered to the app byte for byte, as MCP already does: a secret may start or end with whitespace.
        'env_vars.*',
        // files/put-contents writes this as the file: a lockfile's final newline matters.
        'contents',
        // An operator image is built from these as written, so the CLI and the API store the same build.
        'dockerfile',
        'build_args.*',
    ];

    /**
     * Laravel trims a NUL as whitespace, which would store `"n\0"` as `n` silently: a value holding one is left
     * as sent, so its rules ({@see NoNulByte}) refuse it by name.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function transform($key, $value)
    {
        if (is_string($value) && str_contains($value, "\0")) {
            return $value;
        }

        return parent::transform($key, $value);
    }
}
