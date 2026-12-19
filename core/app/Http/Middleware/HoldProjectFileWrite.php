<?php

namespace App\Http\Middleware;

use App\Auth\RequestToken;
use App\Http\Responses\Refusal;
use App\Lib\Project\ProjectFileWrites;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A file manager write runs as one of the project's running writes, which a suspend waits for, and is refused when a
 * suspend waits or the project was saved as suspended since EnsureProjectNotSuspended read it. As that one, it leaves
 * the operator's own calls, which carry no token, alone.
 */
class HoldProjectFileWrite
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = RequestToken::of($request) === null ? null : User::findByUsername((string) $request->route('username'));
        if ($user === null) {
            return $next($request);
        }

        $entry = ProjectFileWrites::begin($user);
        if ($entry === null) {
            return self::refusal((string) $user->username);
        }
        try {
            if (User::query()->whereKey($user->getKey())->value('status') === 'suspended') {
                return self::refusal((string) $user->username);
            }

            return $next($request);
        } finally {
            ProjectFileWrites::end($user, $entry);
        }
    }

    /** As EnsureProjectNotSuspended answers a write it refuses. */
    private static function refusal(string $username): JsonResponse
    {
        return Refusal::json(409, 'project', EnsureProjectNotSuspended::CODE, "Project '{$username}' is suspended: its files, databases, cron jobs, "
            .'accounts, domains and deploys cannot be changed until it is unsuspended.', $username);
    }
}
