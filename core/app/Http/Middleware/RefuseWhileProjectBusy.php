<?php

namespace App\Http\Middleware;

use App\Lib\Project\ProjectRebuild;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * WP-CLI run during a restore reads half-copied files, and during a push or rebuild it changes what is being
 * replaced, so writes get the busy 409 while the project has such work queued or running. Reads pass.
 */
class RefuseWhileProjectBusy
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            $user = User::findByUsername((string) $request->route('username'));
            if ($user !== null) {
                app(ProjectRebuild::class)->assertIdle($user);
            }
        }

        return $next($request);
    }
}
