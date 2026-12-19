<?php

namespace App\Rules;

use App\Lib\Vault\RequestVault;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A smarthost username, sent as itself. It is not a secret, so the vault does
 * not hold it: a read of the mail settings returns it as stored. passwd.client is
 * `host:username:password` and Exim's authenticators take the username up to the
 * first `:`, so a username with one logged in as its first part, the rest taken as
 * the password: it is refused.
 */
final class EximUsername implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (RequestVault::isReference($value)) {
            $fail('The :attribute is not a secret: send the username itself, not a `vault:` reference. '
                .'Only the passwords and API tokens take a vault reference.');

            return;
        }
        if (is_string($value) && str_contains($value, ':')) {
            $fail('The :attribute must not contain a colon: Exim reads the relay login as username:password and would log in with the part before it.');
        }
    }
}
