<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

/**
 * The root script a Streamlit app is started from, `streamlit run <script>`: run as `python <script>` it executes once
 * in bare mode and exits, with nothing bound. `streamlit_app.py` is Streamlit's own default name; otherwise only the
 * one root script importing Streamlit, as a page of helpers importing it too is a guess.
 */
final class StreamlitScript
{
    private const DEFAULT_NAME = 'streamlit_app.py';

    public static function find(string $projectDir): ?string
    {
        return ImportingRootScript::find($projectDir, 'streamlit', self::DEFAULT_NAME);
    }
}
