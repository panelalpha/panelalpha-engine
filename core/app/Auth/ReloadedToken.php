<?php

namespace App\Auth;

use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Server\Tool;
use Laravel\Sanctum\Sanctum;

/**
 * The calling token as the database holds it now. A guard reads the token once per request and keeps it, and an
 * execute_tools batch runs every call inside one request, so a revoke, an expiry or a narrowed limit would otherwise
 * reach none of the calls still to run.
 */
final class ReloadedToken
{
    /**
     * Why the calling token may not run this tool now, or null when it may or the request carries no token. The row
     * read here replaces the one every guard holds, so the API's own checks on the tool's sub-request read it too.
     *
     * @param  class-string<Tool>  $tool
     */
    public static function refusal(string $tool, string $name): ?string
    {
        $held = RequestToken::of(request());

        if (! $held instanceof PersonalAccessToken) {
            return null;
        }

        $token = PersonalAccessToken::query()->find($held->getKey());

        if (! $token instanceof PersonalAccessToken || ! self::authenticates($token)) {
            return "This token was revoked, has expired or was deleted while the batch ran, so {$name} was not run.";
        }

        self::handToGuards($token);

        $abilities = TokenAbilities::of($token);

        if (! $abilities->mayUseMcp() || $abilities->filterTools([$tool]) === []) {
            return "This token's limits changed while the batch ran and no longer take {$name}, so it was not run.";
        }

        return null;
    }

    /** Sanctum's own test of a token, which it applies only when a guard first reads one. */
    private static function authenticates(PersonalAccessToken $token): bool
    {
        $minutes = config('sanctum.expiration');

        $valid = (! $minutes || (bool) $token->created_at?->gt(now()->subMinutes((int) $minutes)))
            && ! ($token->expires_at?->isPast() ?? false);

        $callback = Sanctum::$accessTokenAuthenticationCallback;

        return is_callable($callback) ? (bool) $callback($token, $valid) : $valid;
    }

    private static function handToGuards(PersonalAccessToken $token): void
    {
        foreach (array_keys((array) config('auth.guards', [])) as $name) {
            $guard = Auth::guard($name);
            $user = $guard->hasUser() ? $guard->user() : null;

            if ($user === null) {
                continue;
            }

            $current = $user->currentAccessToken();

            if ($current instanceof PersonalAccessToken && $current->getKey() === $token->getKey()) {
                $user->withAccessToken($token);
            }
        }
    }
}
