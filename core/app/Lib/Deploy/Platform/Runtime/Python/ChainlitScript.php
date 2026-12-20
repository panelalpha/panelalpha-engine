<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

/**
 * The root script a Chainlit app is started from, `chainlit run <script>`. Run as `python <script>` it either imports the
 * handlers and exits, or, through `chainlit.cli.run_chainlit(__file__)` in a `__main__` block, serves on Chainlit's default
 * address 127.0.0.1:8000, which nothing outside the container can reach. Only the one root script importing Chainlit, as
 * Chainlit has no default name and a helper importing it too is a guess.
 */
final class ChainlitScript
{
    public static function find(string $projectDir): ?string
    {
        return ImportingRootScript::find($projectDir, 'chainlit');
    }
}
