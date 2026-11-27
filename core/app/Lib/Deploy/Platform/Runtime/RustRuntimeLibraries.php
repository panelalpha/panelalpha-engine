<?php

namespace App\Lib\Deploy\Platform\Runtime;

/**
 * Shared libraries a Rust binary links (diesel's libpq) that the slim runtime image lacks, copied from
 * the build image in three steps the root broker runs; both are bookworm, so they are the versions apt would install.
 */
final class RustRuntimeLibraries
{
    /** Relative to the project, beside cargo's own output; the start command points LD_LIBRARY_PATH here. */
    public const DIR = 'target/.panelalpha-libs';

    /** Written by the check only when something is missing: the signal to bundle. */
    public const MISSING_FILE = self::DIR.'/.missing';

    /** The runtime image: writes {@see MISSING_FILE} only when a binary names a library it cannot resolve. */
    public const CHECK = 'check';

    /** The build image: copies what the runtime image lacks into {@see DIR}. */
    public const BUNDLE = 'bundle';

    /** The runtime image again, with the bundle on the path: fails naming anything still unresolved. */
    public const VERIFY = 'verify';

    /**
     * The start command's first statement. A no-op for every binary that
     * needed nothing, which is every Rust deploy before this existed.
     */
    public static function startPrefix(): string
    {
        return 'if [ -d '.self::DIR.' ]; then'
            .' export LD_LIBRARY_PATH="$PWD/'.self::DIR.'${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"; fi;';
    }
}
