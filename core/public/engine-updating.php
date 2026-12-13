<?php

/*
 * The answer while an engine update replaces the code: the installer writes storage/framework/engine-updating
 * before the copy and removes it once the new release has started and migrated, so no request runs against half
 * of each release. It runs before the autoloader and uses nothing of the application.
 *
 * The site-password checks nginx-proxy asks under /api/internal/ still go to the application, so hosted sites
 * keep running through an update. A flag older than ENGINE_UPDATING_SECONDS is ignored, so one an installer
 * could not remove never keeps the API refusing.
 */

if (! function_exists('engine_update_refusal')) {
    define('ENGINE_UPDATING_SECONDS', 1800);

    define('ENGINE_UPDATING_RETRY_SECONDS', 30);

    /** The JSON body of the 503 for this request, or null when it is served as usual. */
    function engine_update_refusal(string $flag, string $uri, int $now): ?string
    {
        if (str_starts_with($uri, '/api/internal/')) {
            return null;
        }
        $written = @filemtime($flag);
        if ($written === false || $written < $now - ENGINE_UPDATING_SECONDS) {
            return null;
        }

        return (string) json_encode([
            'message' => 'The engine is being updated. Try again in a minute.',
            'code' => 'engine_updating',
        ]);
    }

    /** Answers 503 and ends the request while the engine is being updated; returns otherwise. */
    function engine_updating_answer(string $flag, string $uri): void
    {
        $body = engine_update_refusal($flag, $uri, time());
        if ($body === null) {
            return;
        }
        http_response_code(503);
        header('Content-Type: application/json');
        header('Retry-After: '.ENGINE_UPDATING_RETRY_SECONDS);
        echo $body;
        exit;
    }
}
