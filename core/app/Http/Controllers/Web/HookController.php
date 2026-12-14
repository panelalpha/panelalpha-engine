<?php

namespace App\Http\Controllers\Web;

use App\Lib\DeployHook\HookReceiver;
use App\Models\DeployHook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where a git host's push notification lands. No bearer token, since GitHub cannot send one: the credential is
 * an HMAC of the body under a per-hook secret, and the address is unguessable. Registered in
 * `routes/hooks.php`, outside the `api` and `web` groups, so it starts no session, sets no cookie and needs no
 * CSRF token.
 *
 * An address that is not a hook is a bare 404 and is not recorded, so nobody can fill the table.
 */
class HookController
{
    public function receive(Request $request, string $publicId, HookReceiver $receiver): JsonResponse
    {
        $hook = DeployHook::query()->where('public_id', $publicId)->first();

        // A hook whose project is gone answers exactly like one that never was.
        if ($hook === null || $hook->user === null) {
            return new JsonResponse(['message' => 'Not found.'], 404);
        }

        $response = $receiver->receive($hook, $request);

        return new JsonResponse($response->body, $response->status);
    }
}
