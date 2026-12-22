<?php

namespace App\Lib\Deploy\DeployLog;

use App\Lib\Deploy\Dind\DindHostBuilder;

/**
 * The part of a failed build's output that says why: the first announcing line in the build's last attempt, and what followed.
 * Only decides what {@see DeployFailureExplainer} is given: its rules match anywhere, so the whole stderr let a stray warning win.
 */
final class FailureOutput
{
    /**
     * How far back to look for the failure. A build stage's own output is tens
     * of lines; beyond that is a previous stage's, which did not fail.
     */
    private const WINDOW = 80;

    /** How much of the failing region to keep. */
    private const CONTEXT = 12;

    /** How much of a failed build step's own output to keep: a cause can sit dozens of lines up, under a backtrace. */
    private const STEP_LINES = 60;

    /**
     * A build step its memory limit stopped. The compile errors printed above
     * it are symptoms, and can be further up than CONTEXT reaches.
     */
    private const MEMORY_EXHAUSTED = '/(?:ResourceExhausted:|did not complete successfully:)[^\n]*cannot allocate memory/';

    /**
     * A host build container the kernel OOM-killed: {@see DindHostBuilder::OOM_REPORT} (or {@see DindHostBuilder::SERVER_OOM_REPORT}
     * when the whole server ran out), printed on the way out, and the sentence HostCompile puts in front of the output. Both come after the compile errors the kill caused (WolfStack: rustc killed at
     * `lto = "thin"`, its `could not compile` some twenty lines above), so a cause region started there never reaches them.
     */
    private const HOST_BUILD_OOM = '/^(?:Out of memory: the kernel killed a process in the host build container'
        .'|Out of memory: the server ran out of memory and the kernel killed a process in the host build container'
        .'|The host build container ran out of memory at its limit'
        .'|The server ran out of memory during the host build)/';

    /** BuildKit's `#<step> <seconds> ` in front of a step's output line, or all of an empty one. */
    private const STEP_PREFIX = '/^#\d+ \d+(?:\.\d+)?(?: |$)/';

    /** Turborepo's stderr line for a task that exited non-zero: the task's own error is on stdout. */
    private const TURBO_TASK_EXIT = '/^[\w@.\/-]+:[a-z][\w:-]*: ERROR: command finished with error:/';

    /** How many lines of the failing region {@see causeLines()} quotes. */
    private const CAUSE_LINES = 4;

    /** A BuildKit step's `ERROR:` line, its `------` frame, or the `ERROR: failed to solve` summary. */
    private const STEP_FAILURE_OR_SUMMARY = '/^(?:#\d+ )?ERROR:|^-{6}$/';

    /** How many of a failed step's last lines tell a failure no rule names apart. */
    private const STEP_TAIL = 6;

    /**
     * A runner's own summary of a package script that failed: pnpm's `ELIFECYCLE  Command failed with exit code 1` and yarn's
     * `error Command failed with exit code 1`. It names no cause, only the exit, so the region is the script's own output.
     */
    private const SCRIPT_FAILED = '/^\s*(?:ELIFECYCLE\s+Command failed|error Command failed)\b/';

    /** A package manager's script banner: npm's and pnpm's `> name@version script`, then `> the command it ran`. */
    private const SCRIPT_BANNER = '/^> (?:\S+@\S+ )?\S/';

    /** How far above the runner's summary its script's banner can sit, before the summary alone has to do. */
    private const SCRIPT_LINES = 60;

    /**
     * A line that says "this is where it died", anchored so prose cannot match: `ERR!` is pnpm, `error:` python or a shell, `ERROR`/`FATAL`
     * webpack or gradle; Maven only by goal and summary lines (all carry a bracket), Go by `.go:` or the last wrapped `imports`, tar's owner refusal before Flutter's advice,
     * and an error a turbo task prints under its `<package>:<task>: ` prefix.
     * Vite and Rolldown open their report with `error during build:` and list what went wrong below it, so that banner leads
     * and an unresolved import, or a path Rolldown could not load, is a cause on its own when the tail cut the banner away.
     */
    private const CAUSE = [
        '/^#\d+ ERROR:/',
        '/^error during build:\s*$/',
        '/\bCould not resolve [\'"][^\'"\n]+[\'"] in \S+/',
        '/\[UNLOADABLE_DEPENDENCY\] Could not load \S+/',
        '/Cannot change ownership to uid \d+, gid \d+: Invalid argument/',
        '/^failed to solve:/',
        '/^Error response from daemon:/',
        '/^runc (?:create|run) failed:/',
        '/^E: (?!List directory \/var\/lib\/apt\/lists\/partial is missing)/',
        // apt's per-source network failure, which it prints below the `Err:` it explains
        // and above the `E: Unable to locate package` it then reports; without it the
        // region starts at that `E:` line and the reason for it is cut off.
        '/^\s*(?:Could not connect to [\w.-]+:\w+ \(|Unable to connect to [\w.-]+:\w+:)/',
        '/^npm error (?!npm error)/',
        '/^npm ERR!/',
        '/^gyp ERR!/',
        '/^\s*error Command failed/i',
        '/^ERR!/',
        '/^\s*error:/i',
        '/^(?:ERROR|FATAL)(?:\s|:)/',
        '/^\[ERROR\]\s+Failed to execute goal/',
        '/^\[ERROR\]\s+(?:BUILD FAILURE|Failed to read|Non-resolvable|Internal error)/',
        '/^[\w.\/@-]+\.go:\d+:\d+:/',
        '/^package [\w.\/-]+: build constraints exclude all Go files/',
        // ...and a dependency it names on a line of its own, with no `package` in front
        // (`github.com/yalue/onnxruntime_go: build constraints exclude all Go files in …`).
        '/^[\w.\/@-]+: build constraints exclude all Go files/',
        '/^\s+imports [\w.\/-]+\S*: (?:build constraints|no required module|cannot find)/',
        '/^no Go files in \//',
        '/^go: go\.mod requires go >= /',
        '/^error: cannot find module providing package /',
        '/^FAILURE: Build failed/',
        // A program the build downloaded that could not start at all: the loader names the library the image lacks,
        // behind Maven's `[INFO]` where a plugin relaying its child's stderr prints it.
        '/error while loading shared libraries: [\w.+-]+\.so(?:\.\d+)*: cannot open shared object file/',
        '/^\* What went wrong:/',
        '/^failed to pull /',
        // Compose's own line for a pull the registry refused: the daemon's error below it does not name the image.
        '/^\s*Image\s+\S+\s+Error\s/',
        // The engine's sentence for a port another container holds, which names that container; the daemon's line does not.
        '/^Port \d+ is already allocated inside the account\b/',
        '/^unable to get image /',
        '/^service "[^"]+" has neither /',
        '/^dependency failed to start:/',
        '/^service "[^"]+" didn\'t complete successfully/',
        '/^gyp: /',
        '/^\s*ELIFECYCLE\s+Command failed with exit code \d+/',
        '/^\s*PHP Fatal error:/i',
        '/^Traceback \(most recent call last\)/',
        '/^LoadError: cannot load such file -- /',
        '/^fatal:/',
        '/^(?:Memory cgroup )?[Oo]ut of memory\b/',
        '/^Killed\b/',
        '/^[\w@.\/-]+:[a-z][\w:-]*: (?:Error|ERROR|error)(?::|\s)/',
    ];

    /**
     * TypeScript's own diagnostic (`src/x.ts(12,5): error TS1117: ...`), as `tsc` prints it and as a Turborepo task relays it
     * under its `<package>:<task>: ` prefix. Not one of {@see CAUSE}: a build may print it and carry on (`tsc || true`), so it is
     * the cause only when nothing else in the window is one ({@see typescriptErrorAt()}).
     */
    private const TYPESCRIPT_ERROR = '/\berror TS\d{4,5}:/';

    /**
     * Lines of {@see CAUSE} that say a command failed and not why, a turbo task's prefix taken off: a TypeScript error above
     * them is the reason. The lines npm closes a failed workspace script with, and BuildKit's for a step that exited.
     */
    private const REPORTS_ONLY_THE_EXIT = [
        self::SCRIPT_FAILED,
        '/^npm (?:error|ERR!)\s+(?:code \d+$|errno \d+$|path |workspace |location |command |Lifecycle script |A complete log of this run|\/\S+\.log$)/',
        '/^ERROR\s+\S+#\S+: command .* exited \(\d+\)$/',
        '/^(?:#\d+ )?(?:ERROR: )?(?:failed to solve: )?process .* did not complete successfully: exit code: \d+/',
    ];

    private const TURBO_PREFIX = '/^[\w@.\/-]+:[a-z][\w:-]*: /';

    /** How much of a runner's own output to keep above the exit line it closed with: a workspace build's cause sits well above it. */
    private const SUMMARY_CONTEXT = 24;

    /**
     * Cargo's line for a crate rustc failed. It names the crate and nothing else: why is in what rustc printed above it, and
     * cargo 1.100 follows it with `build failed, waiting for other jobs` and every other crate's warnings (chirpstack, omni).
     */
    private const CARGO_COMPILE_FAILED = '/^error: could not compile `[^`]+`/';

    /** rustc's own error, with or without a code (`error[E0599]: …`, `error: proc macro panicked`); not cargo's summary or rustc's count. */
    private const RUSTC_ERROR = '/^error(?:\[E\d{4}\])?: (?!could not compile `|aborting due to )/';

    /** A rustc or cargo warning, which opens a block like an error does. */
    private const RUSTC_WARNING = '/^warning(?:\[[\w-]+\])?: /';

    /** A line under a rustc diagnostic's header: its location, source excerpt, gutter, notes and help. */
    private const RUSTC_DETAIL = '/^\s*(?:-->|:::|\||\d+\s*\||=\s|help:|note:|\.\.\.\s*$)/';

    /** How far above cargo's summary the crate's first rustc error can sit: a crate's errors run to dozens of lines each (docs.rs). */
    private const RUSTC_LINES = 160;

    /**
     * A task runner reporting that the script it ran exited, which repeats the exit code and names no cause of its own. Bun
     * prints `error: script "build" exited with code 127` after the script's own output, Turborepo `ERROR  run failed: command
     * exited (127)`. Both announce a cause to {@see isCause()} and then cut off the lines above them, which is where the cause is
     * (superserve: `uv: command not found` five lines up; UniVA: `Module not found: Can't resolve '@upstash/redis'`).
     */
    private const EXIT_SUMMARY = [
        '/^(?:[\w@.\/-]+:build: )?error: script "[^"]*" exited with code \d+$/',
        '/^ERROR\s+run failed: command .* exited \(\d+\)$/',
        '/^ERROR\s+command \([^)]*\).* exited \(\d+\)$/',
        '/^npm error Lifecycle script .* failed with error:$/',
        '/^error: (?:pre|post)?(?:install|prepare) script from "[^"]+" exited with \d+$/',
        self::TURBO_TASK_EXIT,
    ];

    /**
     * Benign lines that must never lead: advisory warnings (npm's installs anyway), progress, banners (Turborepo's telemetry notice), permission notices a host build expects, and
     * a Makefile's `git describe` without a .git. Never `#N ERROR`, npm's error object, `level=error`, Maven's `[ERROR]`, another `mkdir` or `ERROR:`, or real git failures.
     */
    private const NOISE = [
        '/^npm warn\b/i',
        '/^npm notice\b/i',
        '/^warning\s/i',
        '/^Picked up (?:JAVA_TOOL_OPTIONS|_JAVA_OPTIONS)/',
        '/^time="[^"]*" level=(?:debug|info|warning)\b/',
        '/^#\d+ (?:DONE|CACHED)\b/',
        '/^#\d+ \[[^\]]*\]\s/',
        '/^<s> /',
        '/^\[\d+\.\d+s\]\s*$/',
        '/^\[INFO\](?!.*error while loading shared libraries)/',
        '/^WARNING: /',
        '/\w{3} \d{1,2}, \d{4} \d{1,2}:\d{2}:\d{2} [AP]M [\w.$]+ [\w$<>]+$/',
        '/^mkdir: cannot create directory (?:\'|"|‘)\/root(?:\'|"|’):/',
        '/^mkdir: Permission denied$/',
        '/^Can not write to \S+\/copy_reference_file\.log\. Wrong volume permissions\? Carrying on \.\.\.$/',
        '/^ERROR: Unable to open log: Permission denied$/',
        '/^\s*(?:Image|Network|Volume|Container)\s+\S+\s+(?:Pulling|Pulled|Building|Built|Creating|Created'
            .'|Starting|Started|Waiting|Healthy|Running|Recreate|Recreated|Stopping|Stopped|Removing|Removed'
            .'|Skipped)(?:\s+[\d.]+s)?\s*$/',
        '/^\s*[0-9a-f]{12}\s+(?:Pulling fs layer|Waiting|Downloading|Download complete|Verifying Checksum'
            .'|Extracting|Pull complete|Already exists)\b/',
        '/^Unable to find image \'[^\']+\' locally$/',
        '/^[\w.-]+: Pulling from [\w.\/:-]+$/',
        '/^[0-9a-f]{12}: (?:Pulling fs layer|Waiting|Downloading|Download complete|Verifying Checksum'
            .'|Extracting|Pull complete|Already exists)\b/',
        '/^Digest: sha256:[0-9a-f]{64}$/',
        '/^Status: (?:Downloaded newer image|Image is up to date) for \S+$/',
        '/^E: List directory \/var\/lib\/apt\/lists\/partial is missing\. - Acquire \(13: Permission denied\)$/',
        '/^(?:#\d+ \d+(?:\.\d+)? )?fatal: not a git repository\b/',
        '/^Attention:$/',
        '/^(?:Turborepo now collects completely anonymous telemetry|This information is used to shape the Turborepo roadmap'
            .'|You can learn more, including how to opt-out)\b/',
        '/^https:\/\/turborepo\.(?:com|org)\/docs\/telemetry$/',
        // pnpm's install summary: one `+ name version` per package it added, the headers it groups them under, its progress bar
        // and its closing line, so a failed script after it does not report that list as the reason.
        '/^[+-] [\w@\/.~-]+ \d[\w.+-]*(?: \(\d[\w.+-]* available\))?$/',
        '/^(?:dev|optional)?[Dd]ependencies:$/',
        '/^Scope: all \d+ workspace projects$/',
        '/^Lockfile is up to date, resolution step is skipped$/',
        '/^Progress: resolved \d+.*$/',
        '/^Packages: \+\d+$/',
        '/^\++$/',
        '/^Done in \d+(?:\.\d+)?m?s(?: using \S+ v\S+)?\.?$/',
        // A Cargo build script's directives to Cargo, which Cargo echoes under `--- stdout` when the script fails. A `-sys`
        // crate that probes pkg-config prints twenty and more `cargo:rerun-if-env-changed=` lines, which would push the
        // reason under `--- stderr` out of the region. `cargo:warning=` and `cargo::error=` carry the script's own words
        // and stay.
        '/^(?:#\d+ \d+(?:\.\d+)? )?\s*cargo::?(?!warning=|error=)[a-z][\w-]*=/',
        '/^\s*$/',
    ];

    /**
     * The region of $output to explain. When nothing announces a cause (Composer's `Your requirements could not be resolved` does
     * not), the whole window is returned: bounded to WINDOW non-noise lines, it keeps whatever the explainer can recognise.
     */
    public static function select(string $output): string
    {
        $lines = preg_split('/\r?\n/', self::plainSpaces($output)) ?: [];
        $built = self::builtTags($lines);
        $lines = array_values(array_filter(
            $lines,
            static fn (string $l): bool => ! self::isNoise($l) && ! self::isPullOfBuiltTag($l, $built)
        ));
        if ($lines === []) {
            return '';
        }

        $window = array_slice($lines, -self::WINDOW);
        foreach ($window as $i => $line) {
            if (preg_match(self::MEMORY_EXHAUSTED, $line) === 1 || preg_match(self::HOST_BUILD_OOM, $line) === 1) {
                return trim(implode("\n", array_slice($window, $i, self::CONTEXT)));
            }
        }

        $region = self::causeRegion($lines, $window)
            ?? self::cargoRegionAboveWindow($lines)
            ?? self::summaryRegion($window)
            ?? trim(implode("\n", $window));

        return self::typescriptRegion($window, $region) ?? $region;
    }

    /**
     * The region from the TypeScript error that failed the build, when $region, chosen without it, names no cause: neither a
     * line of the window nor a rule of the explainer's says more than that a command failed.
     *
     * @param  list<string>  $window
     */
    private static function typescriptRegion(array $window, string $region): ?string
    {
        $at = self::typescriptErrorAt($window);
        if ($at === null || ! in_array(DeployFailureExplainer::match($region)['rule'] ?? null, [null, DeployFailureExplainer::BUILD_STEP_FAILED], true)) {
            return null;
        }

        return trim(implode("\n", array_slice($window, $at, self::CONTEXT)));
    }

    /**
     * The first TypeScript error in $window, when no line there announces a cause of its own; a BuildKit step's only when that
     * step is the one that failed. Null otherwise.
     *
     * @param  list<string>  $window
     */
    private static function typescriptErrorAt(array $window): ?int
    {
        $first = null;
        $failedStep = self::failedStepNumber($window);
        foreach ($window as $i => $line) {
            if (self::isCause($line) && ! self::reportsOnlyTheExit($line)) {
                return null;
            }
            $ofAnotherStep = $failedStep !== null && preg_match('/^#(\d+) /', $line, $m) === 1 && $m[1] !== $failedStep;
            if ($first === null && ! $ofAnotherStep && preg_match(self::TYPESCRIPT_ERROR, $line) === 1) {
                $first = $i;
            }
        }

        return $first;
    }

    /** @param  list<string>  $lines */
    private static function failedStepNumber(array $lines): ?string
    {
        foreach ($lines as $line) {
            if (preg_match('/^#(\d+) ERROR:/', $line, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    private static function reportsOnlyTheExit(string $line): bool
    {
        $bare = (string) preg_replace([self::STEP_PREFIX, self::TURBO_PREFIX], '', $line);
        foreach (self::REPORTS_ONLY_THE_EXIT as $pattern) {
            if (preg_match($pattern, $bare) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cargo's warnings can fill the whole window after a crate failed (artcraft-services: 80 lines of `unused dependency`
     * blocks), so no cause is left in it while cargo's summary sits above it: the region is that crate's, from rustc's error.
     *
     * @param  list<string>  $lines
     */
    private static function cargoRegionAboveWindow(array $lines): ?string
    {
        for ($k = count($lines) - 1; $k >= 0; $k--) {
            if (preg_match(self::CARGO_COMPILE_FAILED, trim((string) preg_replace(self::STEP_PREFIX, '', $lines[$k]))) === 1) {
                return self::rustcRegion($lines, $k);
            }
        }

        return null;
    }

    /**
     * Nothing announced a cause but a task runner said the script it ran exited: the failure is what that script printed, just above
     * the runner's line. The wider region is returned only when the explainer can name the cause in it: a failure no rule knows reports
     * the runner's line alone, which is what telemetry groups on.
     *
     * @param  list<string>  $window
     */
    private static function summaryRegion(array $window): ?string
    {
        for ($i = count($window) - 1; $i >= 0; $i--) {
            if (self::isExitSummary((string) preg_replace(self::STEP_PREFIX, '', $window[$i])) === false) {
                continue;
            }
            $start = max(0, $i - self::SUMMARY_CONTEXT);
            $wide = trim(implode("\n", array_slice($window, $start, $i - $start + 1)));

            return DeployFailureExplainer::match($wide) !== null ? $wide : trim($window[$i]);
        }

        return null;
    }

    /** The line of $output that announces a cause, the first of several, without a BuildKit prefix; null when none does. */
    public static function causeLine(string $output): ?string
    {
        $lines = array_values(array_filter(preg_split('/\r?\n/', $output) ?: [], static fn (string $l): bool => ! self::isNoise($l)));
        $window = array_slice($lines, -self::WINDOW);
        $at = self::typescriptErrorAt($window) ?? array_key_first(array_filter($window, self::isCause(...)));

        return $at === null ? null : trim((string) preg_replace(self::STEP_PREFIX, '', $window[$at]));
    }

    /**
     * The region around the first line in $window that announces a cause, a step's output matched without its BuildKit prefix.
     *
     * @param  list<string>  $lines
     * @param  list<string>  $window
     */
    private static function causeRegion(array $lines, array $window): ?string
    {
        $offset = count($lines) - count($window);
        foreach ($window as $i => $line) {
            if (self::isCause($line)) {
                $at = $offset + $i;

                return self::stepCause($lines, $at)
                    ?? self::scriptBlock($lines, $at)
                    ?? self::rustcRegion($lines, $at)
                    ?? trim(implode("\n", array_slice($lines, self::npmBlockStart($lines, $at), self::CONTEXT)));
            }
        }

        return null;
    }

    /**
     * What the failing region says about why, as a sentence can quote it, without BuildKit's prefixes: from the cause it opens
     * with up to the step's own failure line, or its last lines when nothing announces a cause. At most CAUSE_LINES.
     */
    public static function causeLines(string $output): string
    {
        $region = self::select($output);
        $lines = array_values(array_filter(
            array_map(static fn (string $l): string => trim((string) preg_replace(self::STEP_PREFIX, '', $l)), preg_split('/\r?\n/', $region) ?: []),
            static fn (string $l): bool => $l !== ''
        ));

        return implode("\n", self::namesCause($region) ? self::aboveStepFailure($lines) : array_slice($lines, -self::CAUSE_LINES));
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function aboveStepFailure(array $lines): array
    {
        $kept = [];
        foreach ($lines as $line) {
            if (preg_match(self::STEP_FAILURE_OR_SUMMARY, $line) === 1 || count($kept) === self::CAUSE_LINES) {
                break;
            }
            $kept[] = $line;
        }

        return $kept;
    }

    /**
     * The output without its progress and advisory lines, for a failure no rule matched: a host build's stderr opens with docker's
     * image pull. Nothing else is dropped, as the text may be a sentence the engine already made.
     */
    public static function withoutNoise(string $output): string
    {
        $lines = preg_split('/\r?\n/', self::plainSpaces(trim($output))) ?: [];
        $kept = array_filter($lines, static fn (string $l): bool => ! self::isNoise($l));

        return $kept === [] ? trim($output) : trim(implode("\n", $kept));
    }

    /**
     * The `#N` lines of the first step that reported `#N ERROR:` in `docker compose up --build`'s stdout: Compose writes the build
     * progress there and only the `failed to solve` summary to stderr, so the explainer saw an exit code and never the cause.
     */
    public static function failedBuildStep(string $stdout): string
    {
        $lines = preg_split('/\r?\n/', $stdout) ?: [];
        $step = self::failedStepNumber($lines);
        if ($step === null) {
            return '';
        }

        $own = array_values(array_filter(
            $lines,
            static fn (string $l): bool => str_starts_with($l, '#'.$step.' ')
        ));

        $tail = array_slice($own, -self::STEP_LINES);

        return trim(implode("\n", [...self::npmBlockHeadAboveCut($own, count($own) - count($tail)), ...$tail]));
    }

    /**
     * The head of the `npm error` block that the STEP_LINES cut at $cut falls inside, at most CONTEXT lines; empty when the cut
     * falls outside one. npm prints its reason at the top of the block (`npm error code EUSAGE`, `... are in sync`, the
     * `Missing:` list) and npm 11 some ninety lines of usage below it, so the tail alone kept only the usage and the deploy
     * ended at build-step-failed.
     *
     * @param  list<string>  $own
     * @return list<string>
     */
    private static function npmBlockHeadAboveCut(array $own, int $cut): array
    {
        if ($cut === 0 || ! self::isNpmErrorLine($own[$cut]) || ! self::isNpmErrorLine($own[$cut - 1])) {
            return [];
        }
        $start = self::npmBlockStart($own, $cut - 1);

        return array_slice($own, $start, min(self::CONTEXT, $cut - $start));
    }

    /**
     * The last lines a failed BuildKit step printed above its bare failure lines, without prefixes: where the cause is
     * when no rule names it. Empty without a failed step.
     */
    public static function failedStepTail(string $output): string
    {
        $own = preg_split('/\r?\n/', self::failedBuildStep($output)) ?: [];
        $printed = array_filter(
            array_map(static fn (string $l): string => (string) preg_replace(self::STEP_PREFIX, '', $l), $own),
            static fn (string $l): bool => ! self::isNoise($l) && ! self::isCause($l) && ! self::isExitSummary($l)
        );

        return trim(implode("\n", array_slice($printed, -self::STEP_TAIL)));
    }

    /**
     * The text a failed build process is reported by: the stream the explainer can explain or that names a cause, stderr first,
     * unless that is nothing but noise, as with Maven, whose image and JVM banners go to stderr while its `[ERROR]` lines go to
     * stdout, or nothing but Turborepo's task exit, whose task wrote its own error to stdout. A warning on stderr is not a cause
     * and must not hide one: the frontend-maven-plugin's Apache client writes its cookie notice there, after the build already
     * failed. A host compile writes the build's own output to stdout and only the runner's exit line to stderr, which is why the
     * reason is looked for in both.
     */
    public static function fromStreams(string $stderr, string $stdout): string
    {
        $errors = self::select($stderr);
        $onlyTurboExit = preg_match(self::TURBO_TASK_EXIT, $errors) === 1;
        if ($errors === '' || $onlyTurboExit || ! self::namesCause($errors)) {
            $region = self::select($stdout);
            if (self::namesCause($region)) {
                return $region;
            }
            if (($errors === '' || $onlyTurboExit) && $region !== '') {
                return $region;
            }
        }
        if (DeployFailureExplainer::match(self::select($stderr)) === null) {
            $region = self::select($stdout);
            if ($region !== '' && DeployFailureExplainer::match($region) !== null) {
                return $region;
            }
        }

        return $stderr !== '' ? $stderr : $stdout;
    }

    /** Whether $region holds a line that announces a cause, rather than only a warning or another program's banner. */
    public static function namesCause(string $region): bool
    {
        foreach (preg_split('/\r?\n/', $region) ?: [] as $line) {
            if (self::isCause($line) || preg_match(self::TYPESCRIPT_ERROR, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * When `#N ERROR:` leads, the cause is in what step N printed above it, which no CAUSE pattern knows: the region starts at the
     * shortest tail of the step an explainer rule still recognises, or null, leaving the region at `#N ERROR:`.
     *
     * @param  list<string>  $lines
     */
    private static function stepCause(array $lines, int $at): ?string
    {
        if (preg_match('/^#(\d+) ERROR:/', $lines[$at], $m) !== 1) {
            return null;
        }
        $own = array_values(array_filter(
            array_slice($lines, 0, $at),
            static fn (string $l): bool => str_starts_with($l, '#'.$m[1].' ')
        ));
        $rule = DeployFailureExplainer::match(implode("\n", $own))['rule'] ?? null;
        if ($rule === null) {
            return null;
        }

        for ($k = count($own) - 1; $k >= 0; $k--) {
            $tail = array_slice($own, $k);
            if ((DeployFailureExplainer::match(implode("\n", $tail))['rule'] ?? null) !== $rule) {
                continue;
            }
            $region = implode("\n", array_slice($tail, 0, self::CONTEXT));

            return trim((DeployFailureExplainer::match($region)['rule'] ?? null) === $rule ? $region : implode("\n", $tail));
        }

        return null;
    }

    /**
     * The output the package script at $at printed, from its `> name@version script` banner through the runner's summary: pnpm's
     * `ELIFECYCLE` says only that a script failed, with the reason above it. Null when $at is no runner summary or no banner sits
     * above it.
     *
     * @param  list<string>  $lines
     */
    private static function scriptBlock(array $lines, int $at): ?string
    {
        $bare = static fn (int $i): string => (string) preg_replace(self::STEP_PREFIX, '', $lines[$i]);
        if (preg_match(self::SCRIPT_FAILED, $bare($at)) !== 1) {
            return null;
        }
        $start = null;
        for ($k = $at - 1; $k >= 0 && $at - $k <= self::SCRIPT_LINES; $k--) {
            if (preg_match(self::SCRIPT_BANNER, $bare($k)) === 1) {
                $start = $k;
                break;
            }
        }
        if ($start === null) {
            return null;
        }
        // npm prints the script's name on one banner line and the command it ran on the next; both are the same script.
        while ($start > 0 && preg_match(self::SCRIPT_BANNER, $bare($start - 1)) === 1) {
            $start--;
        }

        return trim(implode("\n", array_slice($lines, $start, $at - $start + 1)));
    }

    /**
     * A Rust crate that did not compile: rustc's first error for the crate, with its location and notes, then cargo's summary and
     * what followed it without the warning blocks, as the summary alone is `could not compile` and the warnings cargo prints after it.
     * Null when $at is neither the summary nor a rustc error with a summary below it, or no rustc error sits above the summary.
     *
     * @param  list<string>  $lines
     */
    private static function rustcRegion(array $lines, int $at): ?string
    {
        $bare = static fn (int $i): string => trim((string) preg_replace(self::STEP_PREFIX, '', $lines[$i]));
        if (preg_match(self::CARGO_COMPILE_FAILED, $bare($at)) !== 1 && preg_match(self::RUSTC_ERROR, $bare($at)) !== 1) {
            return null;
        }
        $summary = null;
        for ($k = $at; $k < count($lines) && $k - $at <= self::RUSTC_LINES; $k++) {
            if (preg_match(self::CARGO_COMPILE_FAILED, $bare($k)) === 1) {
                $summary = $k;
                break;
            }
        }
        if ($summary === null) {
            return null;
        }

        $first = null;
        for ($k = $summary - 1; $k >= 0 && $summary - $k <= self::RUSTC_LINES; $k--) {
            if (preg_match(self::CARGO_COMPILE_FAILED, $bare($k)) === 1) {
                break;
            }
            if (preg_match(self::RUSTC_ERROR, $bare($k)) === 1) {
                $first = $k;
            }
        }
        if ($first === null) {
            return null;
        }

        $region = [$lines[$first]];
        for ($k = $first + 1; $k < $summary && count($region) < self::CONTEXT - 1 && preg_match(self::RUSTC_DETAIL, $bare($k)) === 1; $k++) {
            $region[] = $lines[$k];
        }

        $after = [];
        $inWarning = false;
        for ($k = $summary; $k < count($lines) && count($after) < self::CONTEXT; $k++) {
            if (preg_match(self::RUSTC_WARNING, $bare($k)) === 1) {
                $inWarning = true;

                continue;
            }
            if ($inWarning && preg_match(self::RUSTC_DETAIL, $bare($k)) === 1) {
                continue;
            }
            $inWarning = false;
            $after[] = $lines[$k];
        }

        return trim(implode("\n", [...$region, ...$after]));
    }

    /**
     * Where the `npm error` block holding line $at begins: npm 11 prints a command's whole usage after EUSAGE, longer than WINDOW,
     * which cut off `npm error code` and its reason.
     *
     * @param  list<string>  $lines
     */
    private static function npmBlockStart(array $lines, int $at): int
    {
        if (! self::isNpmErrorLine($lines[$at])) {
            return $at;
        }
        while ($at > 0 && self::isNpmErrorLine($lines[$at - 1])) {
            $at--;
        }

        return $at;
    }

    /** A line of an `npm error` block, a bare `npm error` included, with or without BuildKit's prefix. */
    private static function isNpmErrorLine(string $line): bool
    {
        return preg_match('/^npm error(?:\s|$)/', (string) preg_replace(self::STEP_PREFIX, '', $line)) === 1;
    }

    /**
     * The output with pnpm's thin and no-break spaces (U+2009, U+202F, U+00A0) as plain ones: an ASCII `\s` in a pattern never reaches
     * them, so the `ELIFECYCLE  Command failed with exit code 1` pnpm pads with thin spaces matched no pattern at all.
     */
    private static function plainSpaces(string $text): string
    {
        return str_replace(["\u{2009}", "\u{202F}", "\u{00A0}"], ' ', $text);
    }

    /** A build step's own output carries BuildKit's `#13 249.2 ` prefix, so the bare line is matched too. */
    private static function isCause(string $line): bool
    {
        $bare = (string) preg_replace(self::STEP_PREFIX, '', $line);
        if (self::isExitSummary($bare)) {
            return false;
        }
        foreach (self::CAUSE as $pattern) {
            if (preg_match($pattern, $line) === 1 || preg_match($pattern, $bare) === 1) {
                return true;
            }
        }

        return false;
    }

    /** A runner's own exit line, which says what happened but not why. */
    private static function isExitSummary(string $line): bool
    {
        foreach (self::EXIT_SUMMARY as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /** A `mkdir` of /root matches coreutils' ‘’ quotes too, three bytes each, which a bare `.` never matched. */
    private static function isNoise(string $line): bool
    {
        foreach (self::NOISE as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tags compose says it builds (`Image <tag> Building`). That line is noise
     * and is dropped, so the explainer cannot see it.
     *
     * @param  list<string>  $lines
     * @return array<string, true>
     */
    private static function builtTags(array $lines): array
    {
        $built = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*Image\s+(\S+)\s+Building\b/', $line, $m) === 1) {
                $built[$m[1]] = true;
            }
        }

        return $built;
    }

    /**
     * Compose's pull of a tag it then builds itself: benign, not a missing base image.
     *
     * @param  array<string, true>  $built
     */
    private static function isPullOfBuiltTag(string $line, array $built): bool
    {
        return $built !== []
            && preg_match('/^\s*Image\s+(\S+)\s+Error\s+failed to resolve reference\b/', $line, $m) === 1
            && isset($built[$m[1]]);
    }
}
