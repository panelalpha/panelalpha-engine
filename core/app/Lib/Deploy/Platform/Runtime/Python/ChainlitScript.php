<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\AccountHomeRead;

/**
 * The root script a Chainlit app is started from, `chainlit run <script>`. Run as `python <script>` it either imports the
 * handlers and exits, or, through `chainlit.cli.run_chainlit(__file__)` in a `__main__` block, serves on Chainlit's default
 * address 127.0.0.1:8000, which nothing outside the container can reach. Only the one root script importing Chainlit, as
 * Chainlit has no default name and a helper importing it too is a guess.
 *
 * None when the project starts a web application of its own, which `chainlit run` would leave out: a root script mounts
 * Chainlit, or the Chainlit script or the root entry point holds an application or starts a server. An entry point counts too
 * when it, or a module of the project it imports, only imports a web framework or server or runs one's command, as each starts
 * its application in its own way (`demo.launch()`, `ui.run()`). A script that cannot be read or searched counts as one.
 */
final class ChainlitScript
{
    private const MOUNTS = '/^[^#\n]*\bmount_chainlit\b/m';

    private const SERVES = '/^[^#\n]*(?:'
        .'\b(?:FastAPI|Flask|Starlette|Quart|Litestar|Sanic|Bottle|Dash|create_app|run_simple|run_app|serve|serve_forever)\s*\('
        .'|\b(?:uvicorn|hypercorn|app|application|server|socketio)\.run\s*\('
        .'|\b\w*HTTPServer\s*\()/m';

    private const IMPORTS_SERVER = '/^[ \t]*(?:from[ \t]+|import[ \t]+(?:[^#\n]*,[ \t]*)?)(?:fastapi|starlette|litestar|quart|sanic|flask'
        .'|bottle|falcon|pyramid|cherrypy|django|robyn|tornado|aiohttp\.web|dash|gradio|nicegui|panel|streamlit|mesop|reflex|shiny'
        .'|uvicorn|hypercorn|gunicorn|granian|daphne|waitress|gevent\.pywsgi|werkzeug|http\.server|socketserver|wsgiref|xmlrpc\.server)\b'
        .'|^[ \t]*from[ \t]+aiohttp[ \t]+import[^\n]*\bweb\b/m';

    /** A server's command in a string, as `subprocess.run(['uvicorn', ...])` or `os.system('streamlit run ui.py')` names it. */
    private const RUNS_SERVER = '/^[^#\n]*["\'](?:python[\d.]* -m )?(?:uvicorn|hypercorn|gunicorn|granian|daphne|waitress-serve|streamlit|flask'
        .'|gradio|panel|shiny)(?:["\']| )/m';

    /** How many of the project's modules the entry point's imports are followed through. */
    private const MAX_MODULES = 200;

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

        return $entryPoint === null || $entryPoint === $script || self::servesNothing($projectDir, $entryPoint)
            ? $script
            : null;
    }

    /** Whether neither the script at $entryPoint nor any module of the project it leads to starts a server. */
    private static function servesNothing(string $projectDir, string $entryPoint): bool
    {
        $files = [$entryPoint];
        for ($i = 0; $i < count($files); $i++) {
            $source = $i < self::MAX_MODULES ? AccountHomeRead::contents($projectDir.'/'.$files[$i]) : false;
            if (! is_string($source) || self::mayServe($source)) {
                return false;
            }
            $files = [...$files, ...array_diff(ProjectImports::of($projectDir, $files[$i], $source), $files)];
        }

        return true;
    }

    private static function mayServe(string $source): bool
    {
        foreach ([self::SERVES, self::IMPORTS_SERVER, self::RUNS_SERVER] as $pattern) {
            if (preg_match($pattern, $source) !== 0) {
                return true;
            }
        }

        return false;
    }
}
