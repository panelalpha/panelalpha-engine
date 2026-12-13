<?php

namespace App\Lib\Deploy\Platform\Runtime;

/**
 * Shared libraries a Rust binary links (diesel's libpq) that the slim runtime image lacks, copied from
 * the build image in three steps; both are bookworm, so they are the versions apt would install.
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

    /** Sonames the runtime image resolves itself, which are never copied. */
    private const PROVIDED_FILE = self::DIR.'/.provided';

    /** The candidates the start command picks from. {@see RustRuntime::startCommand()} */
    private const BINARIES = "find ./target/release -maxdepth 1 -type f -perm -u+x ! -name '*.d' ! -name '*.so'";

    /** Each binary on its own, so ldd prints no per-file header. */
    private const LDD = self::BINARIES.' -exec ldd {} \; 2>/dev/null';

    private const NOT_FOUND = "awk '\$2 == \"=>\" && \$3 == \"not\" {print \$1}' | sort -u";

    /** The script of {@see CHECK}, {@see BUNDLE} or {@see VERIFY}. */
    public static function script(string $step): string
    {
        return match ($step) {
            self::CHECK => self::checkScript(),
            self::BUNDLE => self::bundleScript(),
            self::VERIFY => self::verifyScript(),
            default => throw new \InvalidArgumentException("Unknown Rust libraries step {$step}"),
        };
    }

    /**
     * Runtime image: clears the last deploy's bundle, and writes {@see MISSING_FILE} only when a
     * binary names a library it cannot resolve; an image with no ldd is left alone.
     */
    private static function checkScript(): string
    {
        return 'd='.self::DIR.'; rm -rf "$d";'
            .' command -v ldd >/dev/null 2>&1 || exit 0;'
            .' m=$('.self::LDD.' | '.self::NOT_FOUND.');'
            .' [ -z "$m" ] && exit 0;'
            .' mkdir -p "$d" && printf \'%s\n\' $m > '.self::MISSING_FILE.' &&'
            .' { ldconfig -p 2>/dev/null | awk \'NR > 1 {print $1}\';'
            .' '.self::LDD.' | awk \'$2 == "=>" && $3 ~ /^\// {print $1}\'; } | sort -u > '.self::PROVIDED_FILE.' &&'
            .' echo "PANELALPHA: the runtime image has no" $m';
    }

    /**
     * Build image, where ldd gives the whole closure (libpq's Kerberos and LDAP) in one pass;
     * whatever the runtime image already resolves stays out, glibc included.
     */
    private static function bundleScript(): string
    {
        return 'd='.self::DIR.';'
            .' '.self::LDD.' | awk \'$2 == "=>" && $3 ~ /^\// {print $1, $3}\' | sort -u |'
            .' while read -r so path; do'
            .' grep -qxF "$so" '.self::PROVIDED_FILE.' && continue;'
            .' cp -L "$path" "$d/$so" || exit 1;'
            .' echo "PANELALPHA: bundling $so from the build image";'
            .' done';
    }

    /**
     * Runtime image again, with the bundle on the start command's path; anything still unresolved
     * fails the deploy here, naming it, rather than restart-looping behind a 502.
     */
    private static function verifyScript(): string
    {
        return 'd='.self::DIR.';'
            .' m=$(LD_LIBRARY_PATH="$PWD/$d" '.self::LDD.' | '.self::NOT_FOUND.');'
            .' rm -f '.self::MISSING_FILE.' '.self::PROVIDED_FILE.';'
            .' [ -z "$m" ] && exit 0;'
            .' echo "PANELALPHA: the Rust binary needs" $m "and neither the runtime nor the build image has it" >&2;'
            .' exit 1';
    }

    /**
     * The start command's first statement; a no-op for a binary that needs nothing.
     */
    public static function startPrefix(): string
    {
        return 'if [ -d '.self::DIR.' ]; then'
            .' export LD_LIBRARY_PATH="$PWD/'.self::DIR.'${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"; fi;';
    }
}
