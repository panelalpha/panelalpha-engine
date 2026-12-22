<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

/**
 * The root script a Chainlit app is started from, `chainlit run <script>`. Run as `python <script>` it either imports the
 * handlers and exits, or, through `chainlit.cli.run_chainlit(__file__)` in a `__main__` block, serves on Chainlit's default
 * address 127.0.0.1:8000, which nothing outside the container can reach. Only the one root script importing Chainlit, as
 * Chainlit has no default name and a helper importing it too is a guess.
 *
 * None when the project starts a web application of its own, which `chainlit run` would leave out: a root script mounts
 * Chainlit, or the Chainlit script or the root entry point holds an application or starts a server. An entry point that only
 * imports FastAPI or uvicorn counts too, as the application it starts may mount Chainlit from a subdirectory. A script that
 * cannot be read or searched counts as one.
 */
final class ChainlitScript
{
    private const MOUNTS = '/^[^#\n]*\bmount_chainlit\b/m';

    private const SERVES = '/^[^#\n]*(?:'
        .'\b(?:FastAPI|Flask|Starlette|Quart|Litestar|Sanic|Bottle|Dash|create_app|run_simple|run_app|serve|serve_forever)\s*\('
        .'|\b(?:uvicorn|hypercorn|app|application|server|socketio)\.run\s*\('
        .'|\b\w*HTTPServer\s*\()/m';

    private const IMPORTS_SERVER = '/^[ \t]*(?:import|from)[ \t]+(?:fastapi|uvicorn)\b/m';

    /** @param  string|null  $entryPoint  the root script started when this finds none */
    public static function find(string $projectDir, ?string $entryPoint): ?string
    {
        $projectDir = rtrim($projectDir, '/');
        $script = ImportingRootScript::find($projectDir, 'chainlit');
        if ($script === null) {
            return null;
        }
        $contents = ImportingRootScript::contents($projectDir);
        foreach ($contents as $source) {
            if (preg_match(self::MOUNTS, $source) !== 0) {
                return null;
            }
        }
        if (preg_match(self::SERVES, $contents[$script] ?? '') !== 0) {
            return null;
        }

        return $entryPoint === null || $entryPoint === $script || self::servesNothing($contents[$entryPoint] ?? null)
            ? $script
            : null;
    }

    private static function servesNothing(?string $contents): bool
    {
        return $contents !== null
            && preg_match(self::SERVES, $contents) === 0
            && preg_match(self::IMPORTS_SERVER, $contents) === 0;
    }
}
