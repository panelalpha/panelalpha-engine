<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\AccountHomeRead;

/**
 * The root script a Chainlit app is started from, `chainlit run <script>`. Run as `python <script>` it either imports the
 * handlers and exits, or, through `chainlit.cli.run_chainlit(__file__)` in a `__main__` block, serves on Chainlit's default
 * address 127.0.0.1:8000, which nothing outside the container can reach. Only the one root script importing Chainlit, as
 * Chainlit has no default name and a helper importing it too is a guess. A web application that embeds Chainlit
 * (`mount_chainlit`, or FastAPI or uvicorn in the same script) is no script for `chainlit run`, which would serve the chat
 * without the application around it.
 */
final class ChainlitScript
{
    private const EMBEDDED = '/^[^#\n]*(?:\bmount_chainlit\b|\bFastAPI\s*\(|\buvicorn\.run\s*\()/m';

    public static function find(string $projectDir): ?string
    {
        $script = ImportingRootScript::find($projectDir, 'chainlit');
        $contents = $script === null ? false : AccountHomeRead::contents(rtrim($projectDir, '/').'/'.$script);

        return is_string($contents) && preg_match(self::EMBEDDED, $contents) !== 1 ? $script : null;
    }
}
