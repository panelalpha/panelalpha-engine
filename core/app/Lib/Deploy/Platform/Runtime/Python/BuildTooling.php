<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Runtime\JavaNodeTooling;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;

/**
 * Whether a Python build runs a JS tool, and which Node it gets when it does.
 *
 * A `setup.py` may build a frontend before it copies sources: omnigent's `build_py` subclass runs
 * `pnpm install` and `pnpm --filter web run build` for its web UI, so `pip install .` and
 * `uv sync` stop with `omnigent build: Node.js not found on PATH, so the web UI cannot be built`
 * while the `python:*-slim` base we build in carries no Node at all. Same shape as
 * {@see JavaNodeTooling}: only a build whose setup script names a
 * JS tool gets Node; every other Python build keeps the image it resolved.
 */
final class BuildTooling
{
    /**
     * A JS tool as a quoted command in a setup script: `shutil.which("pnpm")`,
     * `subprocess.run(["npm", "run", "build"])`, `["yarn", "build"]`. The quotes keep `nodeenv`,
     * `node-fetch` and a `node` mentioned in prose out of it.
     */
    private const SCRIPT_NODE = '/(["\'])(?:npm|npx|pnpm|yarn|node|corepack)(?:\.cmd)?(?:\1|\s)/';

    /** Setup scripts are small; anything bigger is not one. */
    private const MAX_BYTES = 1048576;

    /**
     * The Node image the build needs, at the root's `engines.node` / `.nvmrc` version, or null
     * when its setup script runs no JS tool.
     */
    public static function nodeImageFor(string $projectDir): ?string
    {
        $root = rtrim($projectDir, '/');
        if ($root === '' || ! is_dir($root)) {
            return null;
        }

        $path = $root.'/setup.py';
        if (! is_file($path) || (int) @filesize($path) > self::MAX_BYTES) {
            return null;
        }

        $contents = AccountHomeRead::contents($path);

        return is_string($contents) && preg_match(self::SCRIPT_NODE, $contents) === 1
            ? NodeRuntime::imageFor($root)
            : null;
    }
}
