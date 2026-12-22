<?php

namespace App\Lib\Deploy\DeployLog;

use App\Lib\Deploy\CacheManager\BuiltImage;
use App\Lib\Deploy\Compose\ComposeProjectName;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Dind\InnerBuildLimit;
use App\Lib\Deploy\Dind\RegistryAuth;
use App\Lib\Deploy\Platform\DockerfileBuilder;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\Lib\Deploy\Source\ArchiveSafety;
use App\Lib\Findings\Finding;
use App\Lib\Findings\FindingException;
use App\Support\DockerHubLogin;
use App\System\Privileged;
use App\System\Project\Dind\AppLauncher;
use App\System\Project\Dind\SysboxDaemons;

/**
 * Turns a failed build's BuildKit output into one sentence naming the cause, or null when nothing matched. Rule slugs are
 * identifiers telemetry reports, so renaming one splits that failure's history on the receiving end.
 */
class DeployFailureExplainer
{
    /** Leads the failure of a redeploy whose new version the switch refused for an empty page. */
    public const EMPTY_NEW_VERSION = 'The new version answers with an empty page';

    /** Leads the failure of a deploy whose submodules could not be fetched. */
    public const SUBMODULE_FAILURE = "The repository's submodules could not be fetched";

    /** Follows `Could not read <name>: ` in the refusal of an uploaded archive its own listing tool (unzip, tar) cannot read. */
    public const UNREADABLE_ARCHIVE = 'the file is empty, damaged or not a';

    /** Follows `The archive <name> ` in the refusal of an uploaded archive that lists no file, only folders or nothing at all. */
    public const EMPTY_ARCHIVE = 'holds no files, so there is nothing to deploy';

    /** The id of the last-resort rule below, which can only say a build step failed, not why. */
    public const BUILD_STEP_FAILED = 'build-step-failed';

    /** What a failure is called when no rule explains it. */
    public const DEPLOY_FAILED = 'deploy_failed';

    public const APP_DID_NOT_START = 'app_did_not_start';

    public const REBUILD_FAILED = 'rebuild_failed';

    public const ARCHIVE_REFUSED = 'archive_refused';

    /** Failures of the account's own Docker daemon: no project setting, environment variables included, causes one. */
    public const DAEMON_FAULT_RULES = ['build-daemon-fault', 'build-daemon-lost'];

    /** How an image build's memory is chosen, the end of both of its out-of-memory sentences ({@see withImageBuildMemory()}). */
    private const IMAGE_BUILD_MEMORY_CHOICE = 'project\'s memory limit or the server\'s build memory (DEPLOY_BUILD_MEMORY, '
        .'8 GB or half its RAM by default), whichever is lower.';

    private const REGISTRY_ERROR = '/(?:manifest unknown|manifest for \S+ not found|pull access denied'
        .'|error from registry:\s*denied|failed to resolve source metadata|failed to do request|failed to fetch anonymous token'
        .'|failed to resolve reference (?:"([^"\n]+)"|(\S+)))/i';

    private const MIRROR_SERVER_ERROR = '#unexpected status from (?:HEAD|GET) request to https?://(panelalpha-(?:registry|ghcr)-proxy)(?::\d+)?/\S*:\s*(5\d\d(?: [A-Za-z][A-Za-z ]*[A-Za-z])?)#i';

    private const REGISTRY_REFUSAL = '/unauthorized|authentication required|authorization failed'
        .'|no basic auth credentials|denied: requested access|\b40[13]\b/i';

    /**
     * pkg-config names of window libraries a desktop application links: a build that needs one produces a GUI program,
     * and a PanelAlpha project runs headless, so the build image does not carry them and installing them would not help.
     * Library => what it is, for the message. Deliberately not here: X11, Wayland and PipeWire, which a headless service
     * can link for input or media without ever opening a window.
     *
     * The GTK stack's own libraries that the Rust build image lacks are here too: Cargo runs the `-sys` build scripts in
     * parallel, so a GTK 4 app fails on whichever probe comes first, `pango` as often as `gtk4`. cairo and gdk-pixbuf
     * are not listed: the image carries both.
     */
    private const DESKTOP_TOOLKITS = [
        'gtk+-2.0' => 'the GTK 2 window toolkit',
        'gtk+-3.0' => 'the GTK 3 window toolkit',
        'gtk4' => 'the GTK 4 window toolkit',
        'gdk-3.0' => 'the GDK 3 window library (a GTK 3 dependency)',
        'gdk-4.0' => 'the GDK 4 window library (a GTK 4 dependency)',
        'libadwaita-1' => 'the GNOME Adwaita widgets (a GTK 4 desktop dependency)',
        'webkit2gtk-4.0' => 'the WebKitGTK browser engine',
        'webkit2gtk-4.1' => 'the WebKitGTK browser engine',
        'webkitgtk-6.0' => 'the WebKitGTK browser engine',
        'javascriptcoregtk-4.0' => 'the JavaScriptCoreGTK engine (a WebKitGTK dependency)',
        'javascriptcoregtk-4.1' => 'the JavaScriptCoreGTK engine (a WebKitGTK dependency)',
        'javascriptcoregtk-6.0' => 'the JavaScriptCoreGTK engine (a WebKitGTK dependency)',
        'soup3' => 'libsoup 3 (a WebKitGTK dependency)',
        'sdl2' => 'the SDL2 window and input library',
        'glfw3' => 'the GLFW window library',
        'pango' => 'Pango, the text layout library of the GTK desktop stack',
        'pangocairo' => 'Pango, the text layout library of the GTK desktop stack',
        'atk' => 'ATK, the accessibility toolkit of GTK 3',
        'graphene-gobject-1.0' => 'Graphene, the geometry library of GTK 4\'s renderer',
    ];

    /**
     * A package manager reporting a download that failed on the network: npm 8+ spells it `request to <url> failed,
     * reason: <code>`, which pnpm repeats, and yarn 1 quotes the address with the code after it. The code in the reason
     * keeps a refusal (a 404, a 401) out.
     */
    private const DEPENDENCY_DOWNLOAD_FAILURE = '/request to \S+ failed, reason: [^\n]*?\b(?:ECONNRESET|EPIPE'
        .'|ETIMEDOUT|ESOCKETTIMEDOUT|EAI_AGAIN|ECONNREFUSED|ENOTFOUND|EHOSTUNREACH|ENETUNREACH|socket hang up)\b'
        .'|error An unexpected error occurred: "https?:\/\/[^"\n]*:\s*(?:ECONNRESET|ETIMEDOUT|ESOCKETTIMEDOUT'
        .'|EAI_AGAIN|ECONNREFUSED)\b/i';

    /** apt-get update finding no Release file for a suite of a Debian or Ubuntu repository (the distribution's own, a mirror, or a PPA). */
    private const RELEASE_FILE_GONE_LINE = "E: The repository '(\\S+?\\/(debian|debian-security|ubuntu|ubuntu-ports)\\/?"
        ."|https?:\\/\\/security\\.debian\\.org\\/?) ([a-z]+)([\\w\\/-]*) Release' does not have a Release file";

    private const RELEASE_FILE_GONE = '/'.self::RELEASE_FILE_GONE_LINE.'/i';

    private const DEBIAN_RELEASES = ['jessie' => '8', 'stretch' => '9', 'buster' => '10', 'bullseye' => '11', 'bookworm' => '12', 'trixie' => '13'];

    private const UBUNTU_RELEASES = [
        'trusty' => '14.04', 'xenial' => '16.04', 'bionic' => '18.04', 'cosmic' => '18.10', 'disco' => '19.04',
        'eoan' => '19.10', 'focal' => '20.04', 'groovy' => '20.10', 'hirsute' => '21.04', 'impish' => '21.10',
        'jammy' => '22.04', 'kinetic' => '22.10', 'lunar' => '23.04', 'mantic' => '23.10', 'noble' => '24.04',
        'oracular' => '24.10', 'plucky' => '25.04', 'questing' => '25.10',
    ];

    /** Go's resolver failing a lookup; `no such host` is an answer, a name that does not exist, and is left out. */
    private const DNS_LOOKUP_FAILURE = '/\blookup ([A-Za-z0-9][A-Za-z0-9.-]*) on (\[[0-9A-Fa-f:]+\]|\d{1,3}(?:\.\d{1,3}){3}):53: (?!no such host)([^\n]+)/';

    private const DATABASE_AUTH_FAILURE = '/(password authentication failed for user|Access denied for user .{0,40}using password'
        .'|authentication failed.{0,40}MongoServerError)/i';

    /** A release line's own output that reads like the cause, rather than a traceback heading or a task list. */
    private const APP_DIAGNOSIS = '/\b(?:error|failed|failure|cannot|can\'t|unable|refused|denied|not set|is missing'
        .'|no such|does not exist|not found|exception|fatal|aborted|invalid|unresolved|timeout|timed out)\b/i';

    /**
     * Compose refusing `${NAME:?hint}` / `${NAME?hint}` with nothing set: `required variable NAME is missing a value[: hint]`,
     * from `docker compose` itself or {@see ComposeProjectName}.
     */
    private const COMPOSE_REQUIRED_VARIABLE = '/required variable ([A-Za-z_][A-Za-z0-9_]*) is missing a value(?:: ([^\n]*))?/';

    /**
     * Docker refusing a `ports:` entry: `invalid hostPort: -1` / `invalid containerPort: 65536` (short syntax), `invalid port
     * specification: "-1"` and `invalid port '65536': value out of range` (long syntax). Nothing starts, so it is the file's.
     */
    private const COMPOSE_PORT_INVALID = '/\binvalid (host|container)Port: (\S+)|\binvalid port specification: "([^"\n]*)"'
        ."|\\binvalid port '([^'\\n]*)': value out of range/";

    /**
     * A `-sys` crate's build script that probed pkg-config for a system library and failed. pkg-config-rs names both:
     * `The system library `dbus-1` required by crate `libdbus-sys` was not found.`, or the older `could not find system
     * library 'alsa' required by the 'alsa-sys' crate`. That sentence comes after pkg-config's own output, below the
     * region {@see FailureOutput} keeps, so the third form reads the same two facts from Cargo's line and the probe's
     * echoed command (`> … pkg-config --libs --cflags dbus-1 'dbus-1 >= 1.6'`), which sit at its top.
     */
    private const RUST_PKG_CONFIG_PROBE = '/(?:The system library `([^`]+)` required by crate `([^`]+)` was not found'
        ."|could not find system library '([^']+)' required by the '([^']+)' crate"
        .'|failed to run custom build command for `([^`]+)`(?:(?!failed to run custom build command)[\s\S])*?'
        // A build script that unwraps the probe's error prints it Debug-formatted, its newlines as `\n` (libudev-sys).
        ."(?:\n|\\\\n)[ \t]*>[^\n]*?\bpkg-config --libs --cflags ([^\s'\\\\]+))/i";

    /** A hint sending the reader to the project's own tool: `use occ dev up`, `Run ./setup.sh`, `use \`make env\``. */
    private const SETUP_COMMAND_HINT = '/\b(?:use|run)\s+(?:`|\.\/|[a-z0-9_.-]+\s+(?:dev|up|setup|init|install|bootstrap|env)\b)/i';

    /** How many missing variables a message names before it counts the rest. */
    private const REQUIRED_VARIABLES_NAMED = 5;

    private const DATABASE_KEEPS_OLD_PASSWORD = 'The database was created by an earlier deploy and still expects the old password — '
        .'delete the application\'s database volume, or recreate the application, and deploy again.';

    /**
     * A dependency naming a Linux capability. `privileged` and every `cap_add` outside Docker's default set are removed
     * from a repository's compose file ({@see \App\Lib\Deploy\Compose\ServiceHardener::withSafeCapabilities()}), so an
     * app that still needs one fails on its own check and prints the name it wanted.
     */
    private const CAPABILITY_REQUEST = '/\b(CAP_[A-Z0-9_]+)\b/';

    private const CAPABILITY_NOT_GRANTED = 'A project\'s services run with Docker\'s default capabilities: the engine removes '
        .'`privileged` and any `cap_add` outside that set from a repository\'s compose file, so a service that still needs '
        .'%s cannot start here.';

    /**
     * A MongoDB release refusing the host's kernel (SERVER-121912): `mongo` images from 8.0 on exit at start on Linux
     * 6.19 and newer, Ubuntu 26.04's 7.0.0-NN included, and the community-server image says it in its own words.
     */
    private const MONGODB_KERNEL_REFUSED = '/MongoDB cannot start: Linux kernel versions?\b'
        .'|MongoDB has compatibility issues with the allocator it uses on kernel/i';

    private const MONGODB_KERNEL_ADVICE = 'This MongoDB release refuses to run on the server\'s Linux kernel (6.19 and newer, '
        .'MongoDB SERVER-121912). Pin the service\'s image to one that runs on it, such as `mongo:7.0` or `mongo:8.2`, '
        .'and deploy again; data a newer MongoDB already wrote cannot be opened by an older one.';

    /** postgres 18 refusing a data directory an earlier major wrote ({@see ServiceHardener::withLegacyPostgresDataDir()}). */
    private const DATABASE_MAJOR_CHANGE = '/in (\d+)\+?, these Docker images are configured to store database data'
        .'|there appears to be PostgreSQL data in/i';

    private const DATABASE_MAJOR_ADVICE = 'The database volume was written by an older PostgreSQL major version and the '
        .'service now resolves to PostgreSQL %s, which refuses it: the compose file names a floating tag such as `postgres`. '
        .'Pin the major the data was written with (for example `postgres:17`) and deploy again, or export the data and '
        .'import it into a fresh volume.';

    /**
     * A dependency whose own configuration check refused to let it start, naming what it needs
     * (`ERROR: DB_USER, DB_NAME … must all be set`, `Invalid key: "LLM_ROUTER_MASTER_KEY" but received
     * undefined`, `CREDENTIALS_KEY must be 32 bytes`, `Need to set GRAPHER_TEST_DB_USER non-empty`,
     * `missing project environment variable(s): TELEGRAM_API_ID`). Nothing else in the sentence says those
     * are variables the deploying user has to set.
     */
    private const CONFIG_REFUSAL = '/(?:must (?:all )?be set|(?:is|was) not set|is missing|received undefined'
        .'|missing required|required (?:variable|environment variable|key)|must declare|must be \d+ bytes'
        .'|Invalid (?:key|environment variables?)|set in the project.?s environment variables?'
        .'|missing (?:project )?environment variables?|must specify \S+ to a non-empty value'
        .'|need(?:s)? to set \S+ non-empty)/i';

    /** V8's heap report under BuildKit's `#<step> <seconds> ` prefix: the Node that ran out of heap is an image build's `RUN` step. */
    private const NODE_HEAP_IN_IMAGE_BUILD = '/^#\d+ \d+(?:\.\d+)? +(?:FATAL ERROR:|<--- Last few GCs --->)/m';

    /** A variable name as an application prints it: upper case with at least one underscore, so `DEBUG` is not one. */
    private const CONFIG_NAME = '/\b([A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+)\b/';

    private const CONFIG_NOT_PROVIDED = ' Its own configuration check names environment variables the project does not '
        .'set correctly: %s. Set %s in the project\'s environment variables and deploy again.';

    /**
     * An unhealthy container whose own health check printed nothing at all (a `curl -f`, a silent probe): the
     * sentence then reads as if the application's last lines — often a successful start — were the cause, and
     * nothing says the check itself never passed.
     */
    private const HEALTH_CHECK_SAID_NOTHING = ' Its own health check never passed and printed nothing, so the reason is '
        .'not in it: check that its command exists in the image, probes the port the service serves, and gets time to start.';

    /** $context: the whole output $output was selected from ({@see match()}). */
    public static function explain(string $output, string $context = ''): ?string
    {
        $match = self::match($output, $context);

        return $match === null ? null : $match['message'];
    }

    /**
     * The matching rule and the sentence it produced.
     * A rule's builder gets the whole output too, for context beyond its own match (base-image-unavailable), and $context:
     * the full output $output was selected from ({@see FailureOutput::select()}), for what the selected region leaves out. A
     * failed BuildKit step's region is that step's own lines, so the `Dockerfile:4` BuildKit prints under it is only there.
     * Rules match $output alone: $context never decides which rule names the failure, only what its sentence can add.
     *
     * @return ?array{rule: string, message: string}
     */
    public static function match(string $output, string $context = ''): ?array
    {
        if (trim($output) === '') {
            return null;
        }

        foreach (self::rules() as $rule => [$pattern, $build]) {
            if (preg_match($pattern, $output, $m) === 1) {
                $sentence = $build($m, $output, $context);
                if ($sentence !== null) {
                    return ['rule' => $rule, 'message' => $sentence];
                }
            }
        }

        return null;
    }

    /**
     * Whether $output is Compose refusing a `${NAME:?}` nothing set — a value only the project's owner can choose, which
     * no later step can recover from, unlike every other reason Compose may refuse the file. Asked before the first image
     * is pulled ({@see AppLauncher}), and answered by the pattern that names the rule, so both never disagree.
     */
    public static function missesRequiredComposeVariable(string $output): bool
    {
        return preg_match(self::COMPOSE_REQUIRED_VARIABLE, $output) === 1;
    }

    /**
     * Every rule slug, in match order.
     *
     * @return list<string>
     */
    public static function ruleIds(): array
    {
        return array_keys(self::rules());
    }

    /**
     * Every code a failed deploy can carry that is not a refusal's own.
     *
     * @return list<string>
     */
    public static function failureCodes(): array
    {
        return [...self::ruleIds(), self::DEPLOY_FAILED, self::APP_DID_NOT_START, self::REBUILD_FAILED, self::ARCHIVE_REFUSED, DeployLogger::INTERRUPTED];
    }

    /**
     * A failure as a finding: an exception that knows its finding keeps it, anything else is named by the rule that
     * explained it, else by $fallback.
     *
     * @param  ?array{rule: string, message: string}  $match
     */
    public static function failure(\Throwable|string $cause, ?array $match, string $fallback, string $sentence): Finding
    {
        if ($cause instanceof FindingException) {
            return $cause->finding();
        }

        return new Finding($match['rule'] ?? $fallback, $sentence);
    }

    /** The way out when what a dependency answered is a refused database login. */
    private static function databaseAuthAdvice(string $quoted): string
    {
        return preg_match(self::DATABASE_AUTH_FAILURE, $quoted) === 1 ? ' '.self::DATABASE_KEEPS_OLD_PASSWORD : '';
    }

    /**
     * The way out when a dependency names a capability the engine does not grant: its own sentence names it
     * (`The sandbox needs CAP_SYS_PTRACE …`).
     */
    private static function capabilityAdvice(string $quoted): string
    {
        return preg_match(self::CAPABILITY_REQUEST, $quoted, $m) === 1
            ? ' '.sprintf(self::CAPABILITY_NOT_GRANTED, $m[1])
            : '';
    }

    /** The way out when a database volume is older than the image that now opens it. */
    private static function databaseMajorAdvice(string $quoted): string
    {
        return preg_match(self::DATABASE_MAJOR_CHANGE, $quoted, $m) === 1
            ? ' '.sprintf(self::DATABASE_MAJOR_ADVICE, ($m[1] ?? '') !== '' ? $m[1] : 'a newer major version')
            : '';
    }

    /** The way out when the dependency's MongoDB refuses the host's kernel. */
    private static function mongodbKernelAdvice(string $quoted): string
    {
        return preg_match(self::MONGODB_KERNEL_REFUSED, $quoted) === 1 ? ' '.self::MONGODB_KERNEL_ADVICE : '';
    }

    /**
     * The way out when a dependency refused on configuration it was not given: the variables its own check
     * names are the ones to set on the project. Four names is enough to know where to look; a longer list is
     * counted, because the failure message keeps only a few hundred bytes.
     */
    private static function missingConfigAdvice(string $quoted): string
    {
        if (preg_match(self::CONFIG_REFUSAL, $quoted) !== 1
            || preg_match_all(self::CONFIG_NAME, $quoted, $m) < 1) {
            return '';
        }

        $names = array_values(array_unique($m[1]));
        $listed = implode(', ', array_slice($names, 0, 4));
        if (count($names) > 4) {
            $listed .= ' and '.(count($names) - 4).' more';
        }

        return sprintf(self::CONFIG_NOT_PROVIDED, $listed, count($names) === 1 ? 'it' : 'them');
    }

    /**
     * Every variable the compose file requires and nobody set, each once, with the author's own hint. What the engine can
     * fill (a credential, the app's own address) it has filled before this runs, so what is left
     * is a value only the project's owner knows: an identity provider's client, a domain, a path on their machine.
     */
    private static function composeRequiredVariables(string $output): string
    {
        preg_match_all(self::COMPOSE_REQUIRED_VARIABLE, $output, $all, PREG_SET_ORDER);
        $hints = [];
        foreach ($all as $ref) {
            $hint = trim((string) ($ref[2] ?? ''));
            if (! array_key_exists($ref[1], $hints) || ($hints[$ref[1]] === '' && $hint !== '')) {
                $hints[$ref[1]] = $hint;
            }
        }

        $names = array_map(static fn (string $name): string => "`{$name}`", array_keys($hints));
        $more = count($names) - self::REQUIRED_VARIABLES_NAMED;
        if ($more > 0) {
            $names = [...array_slice($names, 0, self::REQUIRED_VARIABLES_NAMED), "{$more} more"];
        }
        $listed = count($names) > 1
            ? implode(', ', array_slice($names, 0, -1)).' and '.$names[count($names) - 1]
            : $names[0];
        $plural = count($hints) > 1;

        $sentence = "The project's compose file requires ".($plural ? 'the variables ' : 'the variable ').$listed
            .' and nothing sets '.($plural ? 'them' : 'it').', so Docker Compose stopped before any container was created.';

        $said = array_values(array_unique(array_filter($hints, static fn (string $hint): bool => $hint !== '')));
        if ($said !== []) {
            $sentence .= ' The file says: "'.self::sentence(self::clip(implode('; ', array_slice($said, 0, 2)))).'"';
        }

        $sentence .= ' The engine fills required passwords, keys and the app\'s own address itself; '
            .($plural ? 'these are values' : 'this is a value').' only the project\'s owner can choose. Set '
            .($plural ? 'them' : 'it').' under the project\'s environment variables and deploy again.';

        if (preg_match(self::SETUP_COMMAND_HINT, implode(' ', $said)) === 1) {
            $sentence .= ' The hint points at the project\'s own setup command: such a compose file is usually meant to be '
                .'started by that tool (often a local development stack), and may need more than these variables to run on a server.';
        }

        return $sentence;
    }

    /**
     * Which side of the entry Docker named, when it said, and the value it refused.
     *
     * @param  array<int|string, string>  $m
     */
    private static function composePortAdvice(array $m): string
    {
        $side = match ($m[1] ?? '') {
            'host' => ' as the host port',
            'container' => ' as the container port',
            default => '',
        };
        $value = implode('', array_slice($m, 2));

        return "Docker refused a `ports:` entry in the project's compose file: `{$value}`{$side} is not a valid port, so no "
            .'container was started. A port is a number from 1 to 65535, written as `HOST:CONTAINER` (`8080:80`) or as a '
            .'range from low to high (`8000-8010:8000-8010`). Correct that entry, or remove it (the engine publishes the '
            ."application's port itself), and deploy again.";
    }

    /** A quoted line, cut to a length a failure message can carry. */
    private static function clip(string $line): string
    {
        return mb_strlen($line) > 320 ? rtrim(mb_substr($line, 0, 320)).'…' : $line;
    }

    /** A quote ends with a full stop unless it already ends a sentence or was clipped. */
    private static function sentence(string $quote): string
    {
        return preg_match('/[.!?…]$/u', $quote) === 1 ? $quote : $quote.'.';
    }

    /**
     * The file a bundler could not resolve and the file importing it, in Rolldown's wording (`Could not resolve './x' in
     * src/y.ts`) or Rollup's, which Vite and its import-analysis plugin print (`Failed to resolve import "./x" from
     * "src/y.ts"`, `Could not resolve "./x" from "src/y.ts"`). A build that colourises its output is read anyway.
     *
     * @return ?array{0: string, 1: string}
     */
    private static function unresolvedImport(string $output): ?array
    {
        $plain = (string) preg_replace('/\x1B(?:\[[0-9;?]*[A-Za-z]|\][^\x07]*\x07)/', '', $output);
        $patterns = [
            '/Failed to resolve import [\'"]([^\'"\n]+)[\'"] from [\'"]([^\'"\n]+)[\'"]/',
            '/\bCould not resolve [\'"]([^\'"\n]+)[\'"] from [\'"]([^\'"\n]+)[\'"]/',
            '/\bCould not resolve [\'"]([^\'"\n]+)[\'"] in (\S+)/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $plain, $m) === 1) {
                return [$m[1], rtrim($m[2], ':.,')];
            }
        }

        return null;
    }

    /**
     * The path Rolldown could not load and the file importing it, when the path does not exist: Rolldown resolves an alias
     * (`$app/utils/routes`) to a path first and fails to read it, `[UNLOADABLE_DEPENDENCY] Could not load <path>`, then
     * frames the importer as `╭─[ <file>:<line>:<col> ]` and the reason under it. Another reason to fail a load, or a path
     * inside node_modules, which an install owns, is not a file missing from the project.
     *
     * @return ?array{0: string, 1: ?string}
     */
    private static function unloadableDependency(string $output): ?array
    {
        $plain = (string) preg_replace('/\x1B(?:\[[0-9;?]*[A-Za-z]|\][^\x07]*\x07)/', '', $output);
        if (preg_match('/\[UNLOADABLE_DEPENDENCY\] Could not load (\S+)/', $plain, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $path = $m[1][0];
        $report = implode("\n", array_slice(explode("\n", substr($plain, $m[0][1])), 0, 12));
        if (str_contains($path, 'node_modules/') || ! preg_match('/No such file or directory|\bENOENT\b/', $report)) {
            return null;
        }
        $importer = preg_match('/╭─\[\s*([^\]\s]+?)(?::\d+){0,2}\s*\]/u', $report, $f) === 1 ? $f[1] : null;

        return [$path, $importer];
    }

    /**
     * The file an import failed in, by its name alone: Vite resolves a config through a `vite.config.ts.timestamp-…mjs`
     * copy, and the checkout's path would only repeat the account's.
     */
    private static function importingFile(string $path): string
    {
        $path = (string) preg_replace('/\.timestamp-\d+-[0-9a-f]+\.(?:mjs|cjs|js)$/i', '', trim($path));
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /** The line git explained itself in, or the first one when it did not. */
    private static function gitFailureLine(string $output, string $first): string
    {
        return preg_match('/^\s*(?:fatal|error): ([^\n]+)/m', $output, $m) === 1 ? trim($m[1]) : trim($first);
    }

    private static function duration(int $seconds): string
    {
        return $seconds >= 120 && $seconds % 60 === 0 ? intdiv($seconds, 60).' minutes' : "{$seconds} seconds";
    }

    /**
     * The library a {@see self::RUST_PKG_CONFIG_PROBE} match named, in any of its wordings.
     *
     * @param  array<int|string, string>  $m
     */
    private static function pkgConfigProbeLibrary(array $m): string
    {
        return ($m[1] ?? '') !== '' ? $m[1] : (($m[3] ?? '') !== '' ? $m[3] : ($m[6] ?? ''));
    }

    /**
     * The crate a {@see self::RUST_PKG_CONFIG_PROBE} match named, in any of its wordings: Cargo's line carries the
     * version (`libdbus-sys v0.2.5`), pkg-config-rs's sentence names the crate alone, so a dependency loses it.
     *
     * @param  array<int|string, string>  $m
     */
    private static function pkgConfigProbeCrate(array $m): string
    {
        $name = ($m[2] ?? '') !== '' ? $m[2] : (($m[4] ?? '') !== '' ? $m[4] : ($m[5] ?? ''));

        return self::isProjectCrate($name) ? $name : (string) preg_replace('/\s.*$/s', '', $name);
    }

    /** A crate Cargo names with its path (`api v0.1.0 (/home/app/api)`) is the project's own. */
    private static function isProjectCrate(string $name): bool
    {
        return preg_match('/\(\/[^)]*\)\s*$/', $name) === 1;
    }

    /**
     * The version floor pkg-config-rs asked for when it probed $library, from the command line it echoes on failure:
     * `> PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags libheif 'libheif >= 1.23'` → `1.23`.
     */
    private static function pkgConfigVersionFloor(string $output, string $library): string
    {
        $quoted = preg_quote($library, '/');
        if (preg_match("/'".$quoted."\\s*>=\\s*([0-9][0-9.]*)'/i", $output, $m) !== 1) {
            return '';
        }

        return $m[1];
    }

    /**
     * The version of $library the image does carry when pkg-config refused it as too old rather than missing:
     * pkgconf's `Package 'glib-2.0' has version '2.74.6', required version is '>= 2.88'`, or freedesktop pkg-config's
     * `Requested 'glib-2.0 >= 2.88' but version of GLib is 2.74.6`. pkg-config-rs still says "was not found" after either.
     */
    private static function pkgConfigInstalledVersion(string $output, string $library): string
    {
        $quoted = preg_quote($library, '/');
        if (preg_match("/Package '".$quoted."' has version '([0-9][0-9.]*)', required version is/i", $output, $m) === 1
            || preg_match("/Requested '".$quoted."\\s*>=[^']*' but version of [^\\n]*? is ([0-9][0-9.]*)/i", $output, $m) === 1) {
            return rtrim($m[1], '.');
        }

        return '';
    }

    /**
     * The message a panicking Cargo build script gave, in the current
     * (`panicked at file:l:c:` then the message) or pre-1.73 form.
     */
    private static function buildScriptPanic(string $output): ?string
    {
        if (preg_match('/panicked at [^\n]*?:\d+:\d+:[ \t]*\R(?:#\d+[ \t]+)?(?:\d+\.\d+[ \t]+)?([^\n]*\S)/', $output, $p) === 1
            || preg_match("/panicked at '([^'\n]+)', \\S+:\\d+:\\d+/", $output, $p) === 1) {
            return trim($p[1]);
        }

        return null;
    }

    /**
     * Whether $output shows compose building $ref itself: it pulls a tag a sibling builds first, and that pull's not-found is benign.
     * BuildKit's `naming to <ref>` for the same repository marks a tag made here; Compose's `Image <ref> Building`, one whose build failed.
     */
    private static function tagBuiltLocally(string $output, string $ref): bool
    {
        $ref = trim($ref, "\"' ");
        $repo = self::bareRepositoryName($ref);
        if ($repo === '') {
            return false;
        }

        $quoted = preg_quote($repo, '/');

        return preg_match('/naming to \S*'.$quoted.'\b/i', $output) === 1
            || preg_match('/^\s*(?:Image\s+)?(?:\S*\/)?'.$quoted.'(?::\S+)?\s+Building\b/im', $output) === 1;
    }

    /** $ref without its registry, namespace, tag or digest. */
    private static function bareRepositoryName(string $ref): string
    {
        $repo = (string) preg_replace('#^(?:[^/\s]+/)*#', '', $ref);

        return preg_split('/[:@\s]/', $repo)[0] ?? '';
    }

    /**
     * The sentence for an image a registry refused without a login, from the first line that is a registry's answer and not
     * another 401 (an npm or git one during the build); null when there is none.
     */
    private static function registryRefusal(string $output): ?string
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match(self::REGISTRY_REFUSAL, $line) !== 1
                || preg_match('#error from registry|failed to authorize|failed to resolve (?:source metadata|reference)'
                    .'|failed to pull OCI resource|pull access denied|Error response from daemon|/v2/\S+/manifests/#i', $line) !== 1) {
                continue;
            }
            $image = self::refusedImage($line);
            if (preg_match('/pull access denied/i', $line) === 1
                && ($image === null || RegistryAuth::registryFor($image) === 'docker.io')) {
                continue;
            }
            $named = $image === null ? 'An image this project uses' : "The image {$image}";

            return "{$named} could not be downloaded: its registry refused access, so it is private or needs a "
                .'login this project does not have. Give the project one with the registry-auth setting, one '
                ."'host username token' line per registry; if one is set, its token is wrong or cannot read this image.";
        }

        return null;
    }

    private static function refusedImage(string $line): ?string
    {
        foreach ([
            '/failed to pull OCI resource "([^"]+)"/i',
            '/failed to resolve source metadata for (\S+?):\s/i',
            '/failed to resolve reference "([^"]+)"/i',
            '/\bImage (\S+) Error\b/',
        ] as $pattern) {
            if (preg_match($pattern, $line, $m) === 1) {
                return (string) preg_replace('#^docker\.io/(?:library/)?#', '', $m[1]);
            }
        }
        $url = self::manifestUrlImage($line);
        if ($url !== '') {
            return $url;
        }
        // BuildKit asks a registry for an anonymous pull token before it requests any manifest, and a
        // registry that refuses that token (gcr.io answers 403, dhi.io 401) prints no manifest URL at
        // all: the repository is named only inside the token request's scope.
        if (preg_match('#https?://([^/\s"]+)/(?:v2/)?token\?[^\s"]*?scope=repository(?:%3A|:)([^&\s"]+)#i', $line, $m) === 1) {
            $repo = (string) preg_replace('/:pull$/i', '', rtrim(urldecode($m[2]), ':'));
            if ($repo === '') {
                return null;
            }
            $host = in_array($m[1], ['registry-1.docker.io', 'index.docker.io', 'auth.docker.io'], true) ? '' : $m[1].'/';

            return $host.($host === '' ? (string) preg_replace('#^library/#', '', $repo) : $repo);
        }

        return null;
    }

    /**
     * Which kind of failed base-image pull this was, from the daemon's own words, naming the image. Null when every
     * registry error in $output is the benign pull of a tag this same log builds; a later line may name the image an earlier one did not.
     */
    private static function baseImageFailure(string $output): ?string
    {
        $failure = self::baseImageCause($output);

        return $failure === null ? null : self::baseImageMessage(...$failure);
    }

    /** A public image its registry says does not exist: no cache or prewarm brings it back, only another `FROM`. */
    private static function missingPublicBaseImage(string $output): ?string
    {
        $failure = self::baseImageCause($output);
        if ($failure === null || $failure[0] !== 'missing' || ($failure[1] !== '' && BuiltImage::isOurs($failure[1]))) {
            return null;
        }

        return self::baseImageMessage(...$failure);
    }

    /**
     * The most telling cause among the registry errors in $output, with the image it names.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function baseImageCause(string $output): ?array
    {
        $found = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match(self::REGISTRY_ERROR, $line) !== 1) {
                continue;
            }
            $ref = self::registryErrorRef($line) ?: self::tokenScopeImage($line, $output);
            if ($ref !== '' && self::tagBuiltLocally($output, $ref)) {
                continue;
            }
            $cause = self::registryErrorCause($line);
            if (($found[$cause][0] ?? '') === '') {
                $found[$cause] = [(string) preg_replace('#^docker\.io/(?:library/)?#', '', $ref), $line];
            }
        }

        foreach (['schema1', 'no-platform', 'missing', 'missing-or-private', 'private', 'mirror-failed', 'unreachable', 'unknown'] as $cause) {
            if (array_key_exists($cause, $found)) {
                return [$cause, ...$found[$cause]];
            }
        }

        return null;
    }

    /**
     * The image a registry's own manifest URL in $line names, or ''; Docker Hub's host is dropped, and a digest is kept
     * as one. BuildKit prints the reference nowhere else when the step is a `FROM` an argument fills in.
     */
    private static function manifestUrlImage(string $line): string
    {
        if (preg_match('#https?://([^/\s"]+)/v2/(\S+?)/manifests/([^\s"]+)#', $line, $m) !== 1) {
            return '';
        }
        $host = in_array($m[1], ['registry-1.docker.io', 'index.docker.io'], true) ? '' : $m[1].'/';
        $path = $host === '' ? (string) preg_replace('#^library/#', '', $m[2]) : $m[2];
        $ref = str_starts_with($m[3], 'sha256:') ? '@'.$m[3] : ':'.$m[3];

        return $host.$path.$ref;
    }

    /**
     * The image a registry error line names, or ''; `failed to solve:` and BuildKit's `#N ERROR:` put a word there
     * instead, and a `FROM` an argument fills in names the image only in the URL of the request that failed.
     */
    private static function registryErrorRef(string $line): string
    {
        $ref = '';
        foreach ([
            '/failed to resolve source metadata for (\S+?):\s/i',
            '/failed to resolve reference "?([^"\s]+)"?/i',
            '/manifest for (\S+) not found/i',
            '/pull access denied for ([^\s,]+)/i',
            '/(\S+): failed to do request/i',
            '/\bImage (\S+) Error\b/',
            '/Could not get (\S+) into the account/i',
        ] as $pattern) {
            if (preg_match($pattern, $line, $r) === 1 && ! in_array(strtolower($r[1]), ['solve', 'error'], true)) {
                $ref = $r[1];
                break;
            }
        }

        return $ref !== '' ? $ref : self::manifestUrlImage($line);
    }

    /**
     * The image whose registry token BuildKit was fetching, from the token URL's scope, with the tag its
     * `load metadata for` line names when there is one; '' when the line has no token URL.
     */
    private static function tokenScopeImage(string $line, string $output): string
    {
        if (preg_match('/token\/?\?scope=repository(?:%3A|:)([^&"\s]+?)(?:%3A|:)pull&service=([^&"\s]+)/i', $line, $m) !== 1) {
            return '';
        }
        $host = strtolower(rawurldecode($m[2]));
        $image = ($host === 'registry.docker.io' ? 'docker.io' : $host).'/'.rawurldecode($m[1]);
        $tagged = '/load metadata for ('.preg_quote($image, '/').'[:@][^\s:]+(?::[^\s:]+)?)/';

        return preg_match($tagged, $output, $t) === 1 ? $t[1] : $image;
    }

    /**
     * A registry that was reached but did not answer in time, as a slow or throttled mirror does. A connection that was never
     * made (`dial tcp`) or a bare expired deadline may as well be a private network's registry, so neither counts.
     */
    private static function registryTimedOut(string $line): bool
    {
        return preg_match('/TLS handshake timeout|i\/o timeout/i', $line) === 1
            && preg_match('/\bdial tcp\b|\blookup \S+/i', $line) !== 1;
    }

    /**
     * Which kind of failure a registry error line reports, in the daemon's own words. A tag published only as a Docker
     * manifest v2 schema 1 exists and is reachable, but Docker refuses that format, so it is told apart before the rest.
     */
    private static function registryErrorCause(string $line): string
    {
        return match (true) {
            preg_match('/manifest version 2, schema 1 (?:support )?has been removed|deprecated-image-specs/i', $line) === 1 => 'schema1',
            preg_match('/no match for platform in manifest|does not match the specified platform/i', $line) === 1 => 'no-platform',
            preg_match(self::MIRROR_SERVER_ERROR, $line) === 1 => 'mirror-failed',
            preg_match('/:\s*not found\b|manifest unknown|manifest for \S+ not found|name unknown/i', $line) === 1 => 'missing',
            preg_match('/repository does not exist or may require|error from registry:\s*denied\b/i', $line) === 1 => 'missing-or-private',
            preg_match('/unauthorized|denied|authentication required|\b40[13]\b/i', $line) === 1 => 'private',
            preg_match('/failed to do request|dial tcp|no such host|i\/o timeout|connection refused'
                .'|TLS handshake|deadline exceeded|server misbehaving/i', $line) === 1 => 'unreachable',
            default => 'unknown',
        };
    }

    /** The sentence for one kind of base-image failure, naming $ref when the daemon did; $line is the error that said so. */
    private static function baseImageMessage(string $cause, ?string $ref, string $line = ''): string
    {
        $image = $ref === '' ? 'A base image this project asks for' : "The base image {$ref}";

        return match ($cause) {
            'schema1' => "{$image} could not be downloaded: it is published only in Docker's old image format (manifest "
                .'v2 schema 1), which Docker has removed support for, so no server can pull it. The image exists; the '
                .'project has to move to a newer tag of it, one published in the current format.',
            'missing' => $ref !== '' && BuiltImage::isOurs($ref)
                ? self::prunedBaseImage($ref)
                : "{$image} could not be downloaded: its registry says it does not exist. That tag or "
                    .'repository was never published or has been removed, so the project has to name one that exists. '
                    .'If the image\'s repository page is gone as well, the publisher has withdrawn it: no tag of it can '
                    .'be pulled and the service needs an equivalent image.',
            'no-platform' => "{$image} could not be downloaded: its registry publishes it only for another CPU "
                .'architecture, so this server has no image it can run. The reference exists — a repository that adds '
                .'an architecture later publishes the same name again, so a newer tag may work — but an image built '
                .'for a different CPU cannot be. Name a tag published for this server\'s architecture, or build the '
                .'image from source in the project.',
            'missing-or-private' => $ref !== '' && RegistryAuth::registryFor($ref) !== 'docker.io'
                ? self::deniedImage($image, RegistryAuth::registryFor($ref))
                : "{$image} could not be downloaded: Docker Hub refused it, which it does both for a "
                    .'repository that does not exist and for a private one. Check the name the project uses; a private '
                    .'image cannot be pulled from here.',
            'private' => "{$image} could not be downloaded: its registry refused access, so it is private or needs "
                .'credentials this server does not have.',
            'mirror-failed' => self::mirrorFailure($image, $line),
            'unreachable' => self::registryTimedOut($line)
                ? "{$image} could not be downloaded: its registry could not be reached in time, as it did not answer "
                    .'this server before the connection timed out. A registry mirror run for another region can be slow '
                    .'or blocked from here, so name the upstream image instead, or deploy again.'
                : "{$image} could not be downloaded: its registry could not be reached from this server. "
                    .'A registry that only exists on the project\'s own network or CI cannot be used here.',
            default => "{$image} could not be downloaded — it may not exist, may be private, or its registry may be "
                .'unreachable from here.',
        };
    }

    /**
     * BuildKit reports a Docker Hub mirror's error only once the direct fetch it falls back to has failed too, and the
     * anonymous Docker Hub limit counts both against the same server address.
     */
    private static function mirrorFailure(string $image, string $line): string
    {
        preg_match(self::MIRROR_SERVER_ERROR, $line, $m);
        [$mirror, $status] = [$m[1] ?? 'registry mirror', $m[2] ?? '5xx'];
        $sentence = "{$image} could not be downloaded: this server's registry mirror {$mirror} answered \"{$status}\". "
            .'This is a fault on the server, not in the project, and says nothing about whether the image exists.';

        if (strcasecmp($mirror, DockerHubLogin::CONTAINER) !== 0) {
            return $sentence." Deploy again later; if it repeats, the server administrator should read `docker logs {$mirror}`.";
        }
        if (str_starts_with($status, '500') && preg_match('#/manifests/sha256:[0-9a-f]{64}#i', $line) === 1) {
            return self::mirrorMissingDigest($image, $mirror, $status);
        }

        return $sentence.' Fetching it from Docker Hub directly failed as well, most often because Docker Hub refused both '
            .'on its rate limit for anonymous downloads. Deploy again later; if it repeats, the server administrator can '
            .'raise the limit by giving the mirror a Docker Hub login, and should read `docker logs '.DockerHubLogin::CONTAINER.'`.';
    }

    /**
     * The Docker Hub mirror answers 500, not 404, when the digest it is asked for is one Docker Hub no longer has (a missing
     * tag gets its 404), so a digest-pinned image whose publisher withdrew it reads as the mirror's own fault.
     */
    private static function mirrorMissingDigest(string $image, string $mirror, string $status): string
    {
        return "{$image} could not be downloaded: this server's registry mirror {$mirror} answered \"{$status}\", and "
            .'fetching it from Docker Hub directly failed as well. The mirror answers 500 not only for a fault of its own '
            .'but also for an image pinned by digest that Docker Hub no longer has. If the image\'s repository page on '
            .'Docker Hub is gone, the publisher has withdrawn it: no tag or digest of it can be pulled, deploying again '
            .'will not help, and the service needs an equivalent image. If the page is still there, Docker Hub most often '
            .'refused on its rate limit for anonymous downloads: deploy again later; if it repeats, the server administrator '
            ."can raise the limit by giving the mirror a Docker Hub login, and should read `docker logs {$mirror}`.";
    }

    /**
     * A bare `error from registry: denied`: ghcr.io answers that to an anonymous pull both of a private package and of one
     * never published, so the sentence names both, and the two ways out (a login, or building the image from the checkout).
     */
    private static function deniedImage(string $image, string $registry): string
    {
        return "{$image} could not be downloaded: {$registry} refused it, which it does both for a private image and "
            .'for one that was never published. If the project builds this image itself, its compose service needs a '
            .'build: section pointing at the Dockerfile; if the image is private, give the project a login with the '
            ."registry-auth setting, one 'host username token' line per registry.";
    }

    /**
     * A base image we build that is missing from the host, with no rebuild behind it. docker.io never had that tag, so
     * "never published" would send the reader to the wrong name.
     */
    private static function prunedBaseImage(string $ref): string
    {
        return "The base image {$ref} is one this engine builds and is no longer on this server, so the host build "
            .'had nothing to run. Have the engine build it again ahead of deploys (prewarm it), then deploy again.';
    }

    /** A base image we build that the host no longer held, and that this deploy could not rebuild. */
    private static function rebuiltBaseImage(string $ref, ?string $reason = null): string
    {
        $sentence = "The base image {$ref} is not on this server and is one this engine builds; rebuilding it did "
            .'not work, so the host build had nothing to run.';
        $reason = trim((string) $reason);

        return $reason === ''
            ? $sentence.' Deploy again to rebuild it, or prewarm it so it is built ahead of a deploy.'
            : $sentence.' The build said: '.self::clip($reason);
    }

    /**
     * The packages apt could not find, named in the sentence, for apt-package-not-in-release.
     */
    private static function aptMissingPackages(string $output): string
    {
        $names = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $named = preg_match("/E: Package '([^']+)' has no installation candidate/", $line, $m) === 1
                || preg_match('/E: Unable to locate package ([\w.+-]+)/', $line, $m) === 1;
            if ($named && ! in_array($m[1], $names, true)) {
                $names[] = $m[1];
            }
        }
        $listed = implode(', ', array_map(static fn (string $n): string => "`{$n}`", array_slice($names, 0, 4)));
        if (count($names) > 4) {
            $listed .= ' and '.(count($names) - 4).' more';
        }

        return "The project's Dockerfile installs packages the base image's release does not have"
            .($listed === '' ? '' : ": {$listed}")
            .". apt read the image's own package lists and found nothing by those names, which usually means they "
            .'belong to another distribution release rather than the one the Dockerfile builds on. The Dockerfile '
            ."has to install the packages of the image's own release, or build on a base image that carries these, "
            .'and to run apt-get update before the install if it does not.';
    }

    /**
     * An end-of-life release whose package pool was pruned: apt's index still lists the versions, their files answer
     * 404, so apt's own `--fix-missing` advice cannot bring them back. The 404'd file names carry the release
     * (`openssl_1.1.1w-0+deb11u8_amd64.deb` is Debian 11) and yum names CentOS 7's mirrorlist host, so the sentence
     * names the release the reader has to move off instead of a static list that ages.
     */
    private static function packageArchiveGone(string $output): ?string
    {
        $files = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (preg_match('/E: Failed to fetch (\S+)\s+404\s+Not Found/i', $line, $m) !== 1) {
                continue;
            }
            $name = basename(rawurldecode($m[1]));
            if ($name !== '' && ! in_array($name, $files, true)) {
                $files[] = $name;
            }
        }

        // yum has no pool of its own: CentOS 7's mirrorlist host stopped answering for the whole release.
        if (stripos($output, 'mirrorlist.centos.org') !== false) {
            return "A package install in the project's Dockerfile could not download its packages: the base image's "
                .'distribution release no longer serves them, which is what happens once a release reaches end of '
                .'life (CentOS 7). The Dockerfile has to move to a supported base image.';
        }

        if ($files === [] && preg_match(self::RELEASE_FILE_GONE, $output) === 1) {
            return self::releaseFileGone($output);
        }

        $release = self::packageArchiveRelease(implode(' ', $files));
        if ($release === null) {
            return "A package install in the project's Dockerfile could not download its packages: the base image's "
                .'distribution release no longer serves them, which is what happens once a release reaches end of '
                .'life (Debian 11, CentOS 7). The Dockerfile has to move to a supported base image.';
        }

        $named = $files === [] ? '' : ' (`'.implode('`, `', array_slice($files, 0, 2)).'`)';

        return "A package install in the project's Dockerfile could not download its packages: {$release} no longer "
            ."serves them at its mirror{$named}, its package pool having been pruned the way a release's is once it "
            ."reaches end of life. apt's index still lists versions whose files are gone, so `apt-get update` and "
            .'`--fix-missing` cannot bring them back: the Dockerfile has to move to a supported base image.';
    }

    /** The Debian release a 404'd pool file belongs to: `+deb11u5` (or `%2bdeb11u5` in the URL) is Debian 11. */
    private static function packageArchiveRelease(string $output): ?string
    {
        if (preg_match('/(?:\+|%2b)deb(\d+)u(?:\d|\.)/', $output, $m) !== 1) {
            return null;
        }

        $codename = array_flip(self::DEBIAN_RELEASES)[$m[1]] ?? null;

        return 'Debian '.$m[1].($codename === null ? '' : " ({$codename})");
    }

    /**
     * An end-of-life Debian or Ubuntu release moved to the archive: two suites of one codename are gone (buster and
     * buster-updates) from one distribution or mirror, where a PPA or a vendor repository that skips a release lacks only its
     * own one suite, however many of them the Dockerfile adds.
     */
    private static function releaseFileGone(string $output): ?string
    {
        preg_match_all(self::RELEASE_FILE_GONE, $output, $lines, PREG_SET_ORDER);
        $suites = [];
        foreach ($lines as $line) {
            $codename = strtolower($line[3]);
            $suites[$codename.' '.self::packageArchive($line[1])][rtrim($line[1], '/').$line[4]] = $line[2] !== '' ? strtolower($line[2]) : 'debian';
        }
        $gone = array_filter($suites, static fn (array $named): bool => count($named) > 1);
        if ($gone === []) {
            return null;
        }
        $first = (string) array_key_first($gone);
        $codename = explode(' ', $first)[0];
        $ubuntu = str_starts_with((string) reset($gone[$first]), 'ubuntu');
        $version = $ubuntu ? (self::UBUNTU_RELEASES[$codename] ?? null) : (self::DEBIAN_RELEASES[$codename] ?? null);
        $release = $version === null
            ? "the base image's distribution release (`{$codename}`)"
            : ($ubuntu ? 'Ubuntu ' : 'Debian ')."{$version} ({$codename})";
        $archive = $ubuntu ? 'old-releases.ubuntu.com' : 'archive.debian.org';

        return "`apt-get update` in the project's Dockerfile could not read the package lists of {$release}: the "
            ."distribution's mirror no longer has that release, which is what happens once a release reaches end of life "
            ."and moves to {$archive}. Every package install after it fails, so the Dockerfile has to build on a "
            ."supported base image, or point apt at {$archive} to keep the old release.";
    }

    /**
     * The archive an apt repository URL belongs to: every host of the distribution is one, a mirror's `debian-security` is
     * the archive of its `debian`, and any other URL, such as each PPA's, is one of its own.
     */
    private static function packageArchive(string $url): string
    {
        $url = strtolower(rtrim((string) preg_replace('#^[a-z+]+://#i', '', $url), '/'));
        if (preg_match('#^(?:[a-z0-9-]+\.)*(?:debian\.org|(?:archive|security|ports|old-releases)\.ubuntu\.com)/#', $url.'/') === 1) {
            return 'distribution';
        }

        return (string) preg_replace('#/(debian|ubuntu)-(?:security|ports)$#', '/$1', $url);
    }

    /**
     * An archive the account supplied, refused by the engine's own safety checks before a byte is unpacked
     * ({@see ArchiveSafety}). Early, because the sentence is the engine's own: no build output can mean it.
     * latest.json already files the refusal under {@see self::ARCHIVE_REFUSED}; this rule carries it into telemetry
     * as one problem group, with advice that follows the reason.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function archiveRules(): array
    {
        return [
            'archive-refused' => [
                '/^(?:Deploy failed: )?(Archive (?:(?<link>contains a symbolic link)|(?<count>contains too many entries)'
                    .'|(?<special>contains a special file)|(?<hardlink>contains a hard link to a file that is not stored)'
                    .'|(?<long>contains a file or folder name longer than)|(?<renamed>contains a file name unzip would rename)'
                    .'|(?<contains>contains (?:a path outside the project directory|an absolute path|an invalid path))'
                    .'|(?<repack>uses backslashes in file names'
                    .'|lists a member whose type or size cannot be read)|(?<size>unpacks to more than))[^\n]*)/m',
                static fn (array $m): string => "The archive was refused before anything was unpacked: {$m[1]} ".match (true) {
                    ($m['link'] ?? '') !== '' => 'Remove that link from the archive, or replace it with a copy of the '
                        .'file or folder it points to. A link that stays inside the project is accepted.',
                    ($m['count'] ?? '') !== '' => sprintf(
                        'An archive may hold at most %s files and folders. Leave out what the deploy installs or '
                            .'builds itself (node_modules, vendor, build output) and caches, then upload the smaller archive.',
                        number_format(ArchiveSafety::MAX_ENTRIES)
                    ),
                    ($m['special'] ?? '') !== '' => 'Only files, folders and links can be hosted: remove the pipe, socket or '
                        .'device file from the project folder (`find . ! -type f ! -type d ! -type l` lists them), then pack '
                        .'it again.',
                    ($m['hardlink'] ?? '') !== '' => 'Pack the project folder again so each hard link is stored as an '
                        .'ordinary copy of its file: as a .zip, or with `tar --hard-dereference`.',
                    ($m['long'] ?? '') !== '' => 'A letter with an accent or from a non-Latin script takes two to four '
                        .'bytes, so such a name reaches the limit with fewer characters.',
                    ($m['renamed'] ?? '') !== '' => 'Rename that file or folder in the project so its name has only printable '
                        .'characters and is valid UTF-8, with no `;` and a number at its end, then pack it again. '
                        .'`LC_ALL=C find . -name \'*[[:cntrl:]]*\' -o -name \'*;[0-9]*\'` lists most of them.',
                    ($m['contains'] ?? '') !== '' => "An archive carries only the project's own files: no absolute "
                        .'paths, no `..` segments, no special files, and no link pointing outside it. Create it again '
                        .'from inside the folder the site should serve, not from a parent of it.',
                    ($m['repack'] ?? '') !== '' => 'The files are fine; the archive was written by an unusual tool. '
                        .'Pack the project folder again with a standard zip tool (zip, 7-Zip, or Windows\' '
                        .'"Compressed (zipped) folder") or as a .tar.gz, and upload that.',
                    default => 'Leave out what the deploy installs or builds itself (node_modules, vendor, build '
                        .'output) and large media the site can load from elsewhere, then upload the smaller archive.',
                },
            ],
        ];
    }

    /**
     * The engine's own refusal of a pull or branch change, anchored to a line start so no build output can claim it.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function checkoutRules(): array
    {
        return [
            'checkout-refused' => [
                '/^(?:Deploy failed: )?(?:Could not change the checkout: )?(?:Cannot fast-forward: (?:the local branch and '
                    .'(?<ref>\\S+) have diverged|(?<overwrite>the pull would overwrite local changes))'
                    .'|(?<dirty>Working tree is dirty: local changes))/m',
                static fn (array $m): string => match (true) {
                    ($m['dirty'] ?? '') !== '' => 'A branch change was refused and the previous version keeps being '
                        .'served: files are changed on the server (the error names them). Commit and push them, or '
                        .'remove them, then change the branch again.',
                    ($m['overwrite'] ?? '') !== '' => 'A pull was refused and the previous version keeps being served: '
                        .'files changed on the server (the error names them) are also changed by the incoming commits. '
                        .'Commit and push the server\'s changes, or remove them, and pull again, or pull with the '
                        .'`force` strategy to replace them with the remote version.',
                    default => "A pull was refused and the previous version keeps being served: the server's checkout "
                        ."and {$m['ref']} have diverged, after a force push or rebase on the git host, or commits made "
                        .'on the server and never pushed. A fast-forward pull is refused the same way every time. Pull '
                        .'with the `force` strategy to take the remote branch and drop what only the server has, or '
                        ."with `push_first` to merge the server's commits and push them back.",
                },
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function rules(): array
    {
        return [
            ...self::archiveRules(),
            ...self::checkoutRules(),
            ...self::engineMarkerRules(),
            ...self::sysboxRules(),
            ...self::toolchainRules(),
            ...self::composerRules(),
            ...self::nodeEngineRules(),
            ...self::resourceRules(),
            ...self::heapRules(),
            ...self::outOfMemoryRules(),
            ...self::javaPluginRules(),
            ...self::rustRules(),
            ...self::registryRules(),
            ...self::containerStartRules(),
            ...self::buildDaemonRules(),
            ...self::baseImageRules(),
            ...self::packageDownloadRules(),
            ...self::nodeBuildRules(),
            ...self::goRules(),
            ...self::configurationRules(),
            ...self::projectSetupRules(),
            ...self::gitBinaryRules(),
            ...self::missingCommandRules(),
            ...self::installRules(),
            ...self::repositoryRules(),
            ...self::buildArgGuardRules(),
            ...self::releaseRules(),
            ...self::lastResortRules(),
        ];
    }

    /**
     * What the engine words itself (watchdog stops, timeouts, submodules, dependencies, the switch gate and a held port, whose
     * sentences pass as is). First, because each quotes a command line or another program's output that later rules would otherwise claim.
     *
     * @see StepWatchdog
     * @see DependencyFailure
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function engineMarkerRules(): array
    {
        return [
            'host-namespaces-unavailable' => [
                Privileged::HOST_NAMESPACES_UNAVAILABLE,
                static fn (): string => "The engine could not enter the server's namespaces, so no command reached the host. "
                        .'This is a problem on the server, not in the project: the engine\'s root-broker container has to '
                        .'run privileged with `pid: host`, on a host that permits it (no rootless Docker, no sysbox, '
                        .'no unprivileged LXC). Redeploying will not help until that is fixed.',
            ],

            'disk-limit-reached' => [
                '/'.preg_quote(StepWatchdog::DISK_MARKER, '/').' \((.*)\)/',
                static fn (array $m): string => "The deploy was stopped because {$m[1]}, and the account's unused Docker storage was cleared. "
                        .(str_starts_with($m[1], 'the engine host')
                            ? 'Free disk on the host and deploy again; pruning the base images no project has used recently frees the most.'
                            : 'Raise the project\'s disk limit, or make what the deploy downloads and builds smaller.'),
            ],

            'build-stalled' => [
                '/'.preg_quote(StepWatchdog::MARKER, '/').': "(.*?)" printed nothing for (\d+)s\. Last output: ([^\n]*)/',
                static fn (array $m): string => "The build step \"{$m[1]}\" printed nothing for ".self::duration((int) $m[2])
                        ." and was stopped so the deploy could not hang the server. Last output: {$m[3]}. A step"
                        .' silent that long is either waiting on a download or a registry, or working through a large'
                        ." part of the project's files on a server short of CPU or disk; deploy again, and if it stalls"
                        .' at the same step, look at that step in the repository Dockerfile.',
            ],

            'clone-timed-out' => [
                "/The process \"[^\n]*'clone'[^\n]*\" exceeded the timeout of (\\d+) seconds/",
                static fn (array $m): string => 'The repository did not finish cloning within '.self::duration((int) $m[1])
                        .' and the clone was stopped. It is most likely very large, or the link to its git '
                        .'host is slow. Deploy a smaller branch or an archive of the code, or ask the server '
                        .'administrator to raise DEPLOY_CLONE_TIMEOUT.',
            ],

            'submodule-fetch-failed' => [
                '/'.preg_quote(self::SUBMODULE_FAILURE, '/').': ([^\n]*)/',
                static fn (array $m, string $output): string => "The repository's submodules could not be fetched: ".self::clip(self::gitFailureLine($output, $m[1]))
                        .'. A private submodule needs a git token that can read it, and the commit the checkout '
                        .'records must still exist in its repository. A submodule addressed over SSH (git@host:...) '
                        .'is read over HTTPS unless the project has a deploy key, so a private one needs a token for '
                        .'that host or a deploy key that can read it. When the application needs only some of '
                        .'them, name those under `git: {submodules: [...]}` in the app config.',
            ],

            'build-timed-out' => [
                "/The process \"[^\n]*'up'[^\n]*'--build'[^\n]*\" exceeded the timeout of (\\d+) seconds/",
                static fn (array $m): string => 'Building and starting the application did not finish within '.self::duration((int) $m[1])
                        .' and was stopped. The build output is in the deploy log; a build that runs this long '
                        .'is usually waiting on a package registry or download that does not answer.',
            ],

            'step-timed-out' => [
                '/The process "[^\n]*" exceeded the timeout of (\d+) seconds/',
                static fn (array $m): string => 'A deploy step did not finish within '.self::duration((int) $m[1])
                        .' and was stopped. The full output is in the deploy log.',
            ],

            'dependency-failed' => [
                '/^'.preg_quote(DependencyFailure::PREFIX, '/').'(\S+) (?:did not start \(([^)]*)\)|'
                    .preg_quote(DependencyFailure::RUNNING, '/').'|('.preg_quote(DependencyFailure::OUT_OF_MEMORY, '/').')(?: \(limit (\d+) MB\))?)'
                    .'(?: \[health check: ([^\]\n]*)\])?(?:: ([^\n]*))?/m',
                static function (array $m): string {
                    if (($m[3] ?? '') !== '') {
                        return self::dependencyOutOfMemory($m[1], (int) ($m[4] ?? 0));
                    }
                    $state = trim($m[2] ?? '');
                    $running = $state === '' || $state === DependencyFailure::UNHEALTHY;
                    $probe = trim($m[5] ?? '');
                    $said = trim($m[6] ?? '');
                    // The advice lines that say what to do with this dependency go ahead of what it printed,
                    // so a long quote cannot push them past the length the failure message keeps.
                    $kernel = self::mongodbKernelAdvice($said);
                    $sentence = ($running
                        ? "The service {$m[1]} ".DependencyFailure::RUNNING.', so the application was not started.'
                        : "The service {$m[1]} did not start ({$state}), so the application was not started either.")
                        .self::capabilityAdvice($said)
                        .self::databaseMajorAdvice($said)
                        .$kernel
                        .self::missingConfigAdvice($probe.' '.$said);
                    // A MongoDB refusing the kernel has said why; the advice about a silent check would send the reader to it.
                    if ($running && $probe === '' && $kernel === '') {
                        $sentence .= self::HEALTH_CHECK_SAID_NOTHING;
                    }
                    if ($probe !== '') {
                        $sentence .= ' Its health check said: '.self::sentence(self::clip($probe));
                    }
                    if ($said !== '') {
                        $sentence .= ' It printed: '.self::sentence(self::clip($said));
                    }

                    return $sentence
                        .self::databaseAuthAdvice($probe.' '.$said)
                        .' The full output is in the deploy log.';
                },
            ],

            'new-version-empty-page' => [
                '/'.preg_quote(self::EMPTY_NEW_VERSION, '/').'[^\n]*/',
                static fn (array $m): string => $m[0],
            ],

            // A host port another container in the account publishes: the sentence names that container, or says no
            // container of the project holds it, and Docker's bind error under it names neither.
            'port-held-in-account' => [
                '/\bPort \d+ '.preg_quote(AppLauncher::PORT_HELD_IN_ACCOUNT, '/').'\b[^\n]*/',
                static fn (array $m): string => $m[0],
            ],

            // An upload unzip or tar could not even list ({@see \App\Lib\Deploy\Source\UploadedArchive}), refused before a
            // byte was unpacked. The refusal quotes the tool, which later rules could claim; anchored to the start of the
            // line, as the engine's own error starts it, so a build printing the sentence is not this failure.
            'archive-unreadable' => [
                '/^(?:Deploy failed: )?Could not read ([^\n]+?): '.preg_quote(self::UNREADABLE_ARCHIVE, '/').' (\.zip|\.tar\.gz) archive\./m',
                static fn (array $m): string => "The uploaded archive {$m[1]} could not be read: ".self::UNREADABLE_ARCHIVE
                        ." {$m[2]} archive, so nothing was unpacked. Create the {$m[2]} archive again from the project folder "
                        .'and upload it; an upload cut off before it finished leaves a damaged file too.',
            ],

            // An upload that lists, or that zipinfo calls empty, with no file in it ({@see \App\Lib\Deploy\Source\UploadedArchive}):
            // it would replace the project with an empty tree. Anchored like archive-unreadable.
            'archive-empty' => [
                '/^(?:Deploy failed: )?The archive ([^\n]+?) '.preg_quote(self::EMPTY_ARCHIVE, '/').'\./m',
                static fn (array $m): string => "The uploaded archive {$m[1]} holds no files: it is empty or has only folders in it, "
                        .'so nothing was unpacked and there is nothing to deploy. Upload a .zip or .tar.gz of the project\'s '
                        .'files and deploy again.',
            ],
        ];
    }

    /**
     * The container runtime under every account, ahead of every project rule, since a runc start failure is all its step
     * printed. ENOSYS on a mount is a seccomp trap sysbox-fs did not serve; only runtime and BuildKit mount lines count.
     *
     * @see SysboxDaemons
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function sysboxRules(): array
    {
        return [
            'sysbox-not-running' => [
                '/'.preg_quote(SysboxDaemons::NOT_RUNNING, '/').' \(([^)\n]+)\)'
                    .'|failed to get (?:config from sysbox-fs|sysbox-fs mountpoint)'
                    .'|dial unix \/run\/sysbox\/sysfs\.sock: connect: no such file or directory/',
                static fn (array $m): string => 'The sysbox runtime is not running on the engine host ('
                        .(($m[1] ?? '') !== '' ? $m[1] : 'sysbox-fs does not answer').'), so no project container can '
                        .'start or build. This is a problem on the server, not in the project: restart sysbox on the '
                        .'host (`systemctl restart sysbox`), then deploy again.',
            ],

            'sysbox-fs-connection-lost' => [
                '/(?:error mounting|can\'t mask|failed to mount)\b[^\n]*?\bfunction not implemented/',
                static fn (): string => 'The project\'s container lost its connection to sysbox-fs: a mount inside it failed '
                        .'with "function not implemented", which is what it gets once sysbox-fs crashed or was restarted '
                        .'while the container ran. This is a problem on the server, not in the project, and a redeploy '
                        .'alone does not fix it: restart sysbox on the engine host (`systemctl restart sysbox`), then '
                        .'recreate the project\'s container and deploy it again.',
            ],

            // sysbox-fs sets up one FUSE mount per container before the container can start, through the host's
            // fusermount3. Ubuntu 25.10 and later ship an AppArmor profile for fusermount3 that confines FUSE mounts
            // to $HOME, /mnt, /media and /tmp, and sysbox-fs mounts under /var/lib/sysboxfs: the kernel denies the
            // mount and sysbox-runc only reports the initialization error it got back. install-sysbox.sh writes the
            // allowance for that path, so this is a host that has not had it applied.
            'sysbox-fuse-mount-refused' => [
                '/failed to pre-register with sysbox-fs|Initialization error for container-id/i',
                static fn (): string => 'The account container could not start: sysbox-fs failed to set up its FUSE mount '
                        .'for it. On Ubuntu 25.10 and later the fusermount3 AppArmor profile confines FUSE mounts and '
                        .'refuses the one sysbox-fs makes under /var/lib/sysboxfs. This is a problem on the server, not '
                        .'in the project: on the engine host run `bash /opt/panelalpha/shared-hosting/scripts/install-sysbox.sh` '
                        .'(it allows that path through the profile and reloads it), then deploy again. '
                        .'`dmesg | grep fusermount3` shows the denial if that is the cause.',
            ],
        ];
    }

    /**
     * A project that deploys its own Dockerfile builds Go on that file's base image, not on one the engine picks. The
     * official images set `GOTOOLCHAIN=local`, so an older Go refuses instead of fetching the toolchain `go.mod` asks
     * for, and the fix is that `FROM` line. The engine's own Go build ({@see GoRuntime}) gets the plain sentence.
     */
    private static function goToolchainMessage(string $required, string $built, string $output, string $context): string
    {
        $sentence = "This project needs Go {$required}, but it was built with Go {$built}.";
        $file = self::repositoryBuildFile($output, $context);
        if ($file === null) {
            return $sentence;
        }

        return $sentence." The Go version comes from the base image in the repository's {$file}"
            .": change its `FROM golang:` line to one that ships Go {$required} or newer, then deploy again. "
            .'The official Go images set GOTOOLCHAIN=local, so they never download a newer toolchain themselves.';
    }

    /**
     * Toolchains older than the project declares, or missing a tool: `javac`'s own line is matched, not the plugin goal relaying
     * it, and a missing tool is named, as "does not compile: `quote`" would send the reader to their own code.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function toolchainRules(): array
    {
        return [
            'go-toolchain-too-old' => [
                '/go\.mod requires go >= ([0-9.]+).*?running go ([0-9.]+)/is',
                static fn (array $m, string $output = '', string $context = ''): string => self::goToolchainMessage($m[1], $m[2], $output, $context),
            ],

            'java-release-too-new' => [
                '/error: release version ([0-9]+) not supported/i',
                static fn (array $m): string => "This project has to be compiled for Java {$m[1]}, and the build image ships an "
                        .'older JDK, whose compiler refuses it. The full build output is in the deploy log.',
            ],

            // A Gradle build pinning a toolchain the image does not carry. The image holds
            // one JDK (JavaRuntime picks it), so build files pinning more than one cannot
            // resolve them, and Gradle has no toolchain download repository on this server.
            'gradle-toolchain-missing' => [
                '/Cannot find a Java installation on your machine[^\n]*matching: \{languageVersion=(\d+)/',
                static fn (array $m): string => "This Gradle build asks for a Java {$m[1]} toolchain, and the deploy image "
                        ."carries a single JDK, which is not {$m[1]}. Gradle cannot download one on this server. Deploy "
                        ."the project with a Dockerfile that installs JDK {$m[1]}, or unpin the toolchain from the tasks "
                        .'a deploy needs.',
            ],

            // An Android application: the Java image has no Android SDK, and an APK is not
            // what this platform serves.
            'android-sdk-missing' => [
                '/(?:SDK location not found\. Define a valid SDK location'
                    .'|Failed to install the following Android SDK packages)[^\n]*/',
                static fn (): string => 'This is an Android application: its Gradle build needs the Android SDK, which '
                        .'the build image does not carry. An Android build produces an application package rather than a '
                        .'server this platform can run; deploy the server part of the repository, or a Dockerfile.',
            ],

            'java-project-build-failed' => [
                '/(?:\[ERROR\] Failed to execute goal[^\n]*(?:ProjectBuildingException|UnresolvableModelException)'
                    .'|Child module ([^\s]+) of [^\s]+ does not exist'
                    .'|Non-resolvable parent POM for ([^\s:]+))[^\n]*/i',
                static fn (array $m): string => 'Maven could not assemble this project: a module or parent POM it declares is '
                        .'absent'.(($m[1] ?? '') !== '' ? " ({$m[1]})" : (($m[2] ?? '') !== '' ? " ({$m[2]})" : '')).'. '
                        .'The full output is in the deploy log.',
            ],

            'dotnet-windows-only' => [
                '/error NETSDK1100:[^\n]*?\[(?:\/app\/)?([^\]\s]+\.(?:cs|fs|vb)proj)\]/',
                static fn (array $m): string => "{$m[1]} targets Windows (a net*-windows framework, as WinForms and WPF "
                        .'apps do), which the .NET SDK on Linux cannot build. A desktop app has no web server to run here; '
                        .'deploy a project that serves HTTP, such as an ASP.NET Core one.',
            ],

            'rust-build-tool-missing' => [
                '/Could not find `protoc`|Missing dependency: cmake|is `cmake` not installed'
                    ."|Unable to find libclang|collect2: fatal error: cannot find 'ld'/",
                static function (array $m, string $output = ''): string {
                    $tool = match (true) {
                        str_contains($m[0], 'protoc') => '`protoc` (the Protocol Buffers compiler)',
                        str_contains($m[0], 'cmake') => '`cmake`',
                        str_contains($m[0], 'libclang') => '`libclang` (for bindgen)',
                        preg_match('/-fuse-ld=([a-z]+)/', $output, $l) === 1 => "the `{$l[1]}` linker, which the project selects with `-fuse-ld={$l[1]}` in .cargo/config.toml,",
                        default => 'the linker the project selects in .cargo/config.toml',
                    };

                    return "The Rust build needs {$tool} and the build image does not have it. "
                        .'The full output is in the deploy log.';
                },
            ],

            // A project's own CMake build shells out to cargo for its Rust pieces, and no
            // Python image carries a Rust toolchain.
            'native-build-needs-cargo' => [
                '/Cargo is not found!|cargo: (?:command )?not found/i',
                static fn (): string => 'This project builds native code whose Rust parts need the Rust toolchain '
                        .'(`cargo`), which the build image does not carry. The full output is in the deploy log.',
            ],

            // A project's own build backend runs a Node step while pip installs it (a setup.py building a web UI,
            // hatch-jupyter-builder), and the image has no Node that satisfies it: it carries one only for projects
            // whose manifest asks, and a distribution's Node is usually older than such a project's floor.
            'native-build-needs-node' => [
                '/(?:Node\.js (?:[\d.]+ or newer is required|not found on PATH)'
                    .'|Please install Node\.js and npm)/i',
                static function (array $m, string $output = ''): string {
                    $floor = preg_match('/([\d.]+) or newer is required/', $output, $v) === 1
                        ? " {$v[1]} or newer"
                        : '';

                    return 'The project builds a Node.js part of itself while it is installed — its own setup runs '
                        ."npm or pnpm — and the build image has no Node.js{$floor}. The full output is in the "
                        .'deploy log.';
                },
            ],

            // A window library, which none of the rules below can answer with a package: a PanelAlpha project runs
            // headless, so a build that links GTK/WebKitGTK/SDL produces a desktop program nothing can serve, while the
            // packages are ~1 GB and need a display. Above native-library-headers-missing, which sees the same
            // `Package ... was not found in the pkg-config search path` line and would answer "install the headers".
            'rust-build-script-desktop-toolkit' => [
                self::RUST_PKG_CONFIG_PROBE,
                static function (array $m): ?string {
                    $library = self::pkgConfigProbeLibrary($m);
                    $toolkit = self::DESKTOP_TOOLKITS[$library] ?? null;
                    if ($toolkit === null) {
                        return null;
                    }
                    $name = self::pkgConfigProbeCrate($m);
                    $crate = self::isProjectCrate($name)
                        ? "The project's Rust crate `{$name}`"
                        : "The Rust dependency `{$name}`";

                    return "{$crate} needs {$toolkit} (`{$library}`), and a PanelAlpha project runs headless: what this "
                        .'build produces is a desktop application, which no server can serve, so the Rust build image does '
                        .'not install that library. Deploy the part of the repository that runs as a server instead (start '
                        .'its own binary, and for a Cargo workspace exclude the desktop member), or deploy it from a '
                        ."Dockerfile that installs `{$library}` if the program really runs without a display.";
                },
            ],

            'native-library-headers-missing' => [
                '/(The pkg-config command could not be found'
                    .'|pkg-config: not found'
                    .'|Package \\S+ was not found in the pkg-config search path'
                    .'|Could not find \\S+ using pkg-config'
                    .'|Dependency \\S+ not found \\(tried pkg-config\\)'
                    // The compiler's own sentence, which pkg-config never gets to print when a
                    // setup.py includes the header directly (PyAudio: `portaudio.h`).
                    .'|fatal error: [^:\\n]+\\.h: No such file or directory'
                    .'|make sure the \\S+ (?:and \\S+ )?development packages are installed)/i',
                // pkg-config-rs echoes pkg-config's own `Package dbus-1 was not found` and then names the crate and the
                // library: that is the Rust rule's sentence, which says which of the two, not this one's "see the log".
                static fn (array $m, string $output = ''): ?string => preg_match(self::RUST_PKG_CONFIG_PROBE, $output) === 1
                    ? null
                    : 'A dependency has to be compiled and needs development headers that the build '
                        .'image does not carry (pkg-config, or a library it queries). The full '
                        .'output is in the deploy log, naming the dependency.',
            ],
            'build-image-missing-library' => [
                '/error while loading shared libraries: ([\w.+-]+\.so(?:\.\d+)*): cannot open shared object file/',
                static function (array $m, string $output): string {
                    $program = self::programNeedingLibrary($output);

                    return 'The build ran '.($program === '' ? 'a program' : '`'.$program.'`')
                        ." that needs the shared library {$m[1]}, which the build image does not have, so it stopped "
                        .'before doing anything. A build step that downloads its own runtime (the Java '
                        .'frontend-maven-plugin, for one, fetches Node from nodejs.org) gets a binary linked against '
                        .'a library the image carries only sometimes; deploy the project from a Dockerfile that '
                        .'installs it before the build, or drop the step that needs it.';
                },
            ],
        ];
    }

    /**
     * The binary a loader error names: `/app/x/node/node: error while loading shared libraries: libX.so.1: …` prints the
     * program before the loader's own sentence, with Maven's `[INFO]`/`[ERROR]` in front of it.
     */
    private static function programNeedingLibrary(string $output): string
    {
        if (preg_match('/^(?:\[[A-Z]+\]\s+)?(\S+): error while loading shared libraries/m', $output, $m) !== 1) {
            return '';
        }

        return $m[1];
    }

    /**
     * Composer resolves against the runtime image, so a missing extension (`ext-x` to older Composers, `PHP extension ext-x` to 2) is
     * absent from it; a locked package's PHP need is not the project's. A package no source has outranks the conflict sharing its header.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function composerRules(): array
    {
        return [
            'php-version-mismatch' => [
                '/(?:-\s+(\S+)\s+(\S+)\s+)?requires php ([^\s,]+).*?your php version \(([^)]+)\)/is',
                static fn (array $m): string => ($m[1] ?? '') !== '' && $m[1] !== 'Root'
                    ? "The locked package {$m[1]} {$m[2]} needs PHP {$m[3]}, but the project was built with PHP {$m[4]}."
                    : "This project needs PHP {$m[3]}, but it was built with PHP {$m[4]}.",
            ],

            'php-extension-missing' => [
                '/requires (?:PHP extension )?ext-([a-z0-9_]+).*?it is missing from your system/is',
                static fn (array $m): string => "This project needs the PHP extension {$m[1]}, which is not in the PHP image it runs on.",
            ],

            'composer-package-not-found' => [
                '/requires ([A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+)[^,\n]*, it could not be found in any version/',
                static function (array $m, string $output = ''): string {
                    preg_match_all(
                        '/requires ([A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+)[^,\n]*, it could not be found in any version/',
                        $output !== '' ? $output : $m[0],
                        $all
                    );
                    $names = array_values(array_unique($all[1] ?: [$m[1]]));
                    $shown = implode(', ', array_slice($names, 0, 3))
                        .(count($names) > 3 ? ' and '.(count($names) - 3).' more' : '');

                    return 'Composer could not find '.(count($names) === 1 ? 'a package' : count($names).' packages')
                        ." this project requires ({$shown}) in any repository it was given. Such packages "
                        .'usually come from a repository the composer.json does not declare, or the '
                        .'repository is a library meant to be required by another project rather than '
                        .'an application. The full resolver output is in the deploy log.';
                },
            ],

            'composer-unresolvable' => [
                '/Your requirements could not be resolved to an installable set of packages/i',
                static fn (): string => 'This project\'s Composer dependencies cannot all be installed together.'
                    .' The full resolver output is in the deploy log.',
            ],
        ];
    }

    /**
     * Only npm's error form: `npm warn EBADENGINE` reports what some transitive dependency asked for, and the tempered
     * `(?!npm warn)` stops the scan at the next warning line. npm refuses (rather than warns) only under engine-strict, and
     * then prints the ranges as JSON on `notsup Required:` / `notsup Actual:` lines, which is the form a real deploy shows.
     *
     * Yarn 1 refuses with one `error <package>@<version>: The engine "node" is incompatible with this module. Expected
     * version "<range>". Got "<version>"` line, which also names the Node that ran. Its `warning`/`info` form, for an
     * optional dependency, does not stop the install and is left out.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function nodeEngineRules(): array
    {
        return [
            'node-engine-mismatch' => [
                '/npm (?:error|ERR!)[^\n]*Unsupported engine(?:(?!npm warn)[\s\S])*?'
                    .'(?:required:\s*\{?\s*node:\s*\'?([^\'",}]+)|notsup Required:\s*(\{[^\n]*\}))'
                    .'|(?:^|[\s:])error [^\n]*: The engine "node" is incompatible with this module\.'
                    .' Expected version "([^"\n]+)"\. Got "([^"\n]+)"/im',
                static fn (array $m, string $output = '', string $context = ''): ?string => match (true) {
                    ($m[1] ?? '') !== '' => 'This project needs Node '.trim($m[1]).', which does not match the version used to build it.',
                    ($m[2] ?? '') !== '' => self::strictEngineMismatch($m[2], $output),
                    default => self::yarnNodeEngineMessage(trim($m[3]), trim($m[4]), $output, $context),
                },
            ],
        ];
    }

    /**
     * Yarn names the Node that ran. In a repository Dockerfile build (BuildKit's `<file>:<line>` under the failed step) that
     * Node comes from the file's own base image, so the fix is in the FROM line, not in anything the engine picks.
     */
    private static function yarnNodeEngineMessage(string $required, string $got, string $output, string $context): string
    {
        $sentence = "This project needs Node {$required}, but the build ran Node {$got}.";
        $file = self::repositoryBuildFile($output, $context);
        if ($file !== null) {
            return $sentence." The Node version comes from the base image in the repository's {$file}: "
                ."change its FROM line to a Node image that satisfies {$required}, then deploy again.";
        }

        return $sentence;
    }

    /**
     * The repository's own Dockerfile or Containerfile a failed BuildKit step came from: BuildKit's `<file>:<line>` under the
     * step, looked for in the explained region, then in the whole output it was selected from (a `#N ERROR:` region is the
     * step's own lines and stops above it: fxt-yarn's `Dockerfile:4`). Null outside such a build,
     * and for the engine's own generated {@see DockerfileBuilder::FILENAME}, whose base image the engine chose.
     */
    private static function repositoryBuildFile(string $output, string $context): ?string
    {
        foreach ([$output, $context] as $text) {
            if (preg_match('/^(?:#\d+ )?(\S*(?:[Dd]ockerfile|[Cc]ontainerfile)\S*):\d+\s*$/m', $text, $file) === 1) {
                $name = basename($file[1]);

                return $name === DockerfileBuilder::FILENAME ? null : $name;
            }
        }

        return null;
    }

    /**
     * npm's engine-strict refusal, from its JSON `Required:` and `Actual:` lines. npm checks only `node` and `npm`, so other
     * keys (`bun`, `yarn`) are left out. An exact pin is the usual cause: the engine builds on the newest image of the Node
     * major a project asks for, so a pin to one patch release fails as soon as a newer one ships.
     */
    private static function strictEngineMismatch(string $requiredJson, string $output): ?string
    {
        $required = json_decode($requiredJson, true);
        if (! is_array($required)) {
            return null;
        }
        $actual = preg_match('/notsup Actual:\s*(\{[^\n]*\})/i', $output, $a) === 1 ? json_decode($a[1], true) : null;
        $actual = is_array($actual) ? $actual : [];

        $wanted = [];
        $ran = [];
        $pin = null;
        foreach (['node' => 'Node', 'npm' => 'npm'] as $key => $name) {
            if (! is_string($required[$key] ?? null) || trim($required[$key]) === '') {
                continue;
            }
            $range = trim($required[$key]);
            $wanted[] = "{$name} {$range}";
            if ($pin === null && preg_match('/^v?(\d+\.\d+\.\d+)$/', $range, $exact) === 1) {
                $pin = $exact[1];
            }
            if (is_string($actual[$key] ?? null) && $actual[$key] !== '') {
                $ran[] = $name.' '.ltrim($actual[$key], 'v');
            }
        }
        if ($wanted === []) {
            return null;
        }

        $package = preg_match('#Not compatible with your version of node/npm: (\S+)#i', $output, $p) === 1 ? $p[1] : 'This project';
        $sentence = "{$package} requires ".implode(' and ', $wanted).' (package.json engines)'
            .($ran === [] ? '' : ', but the build ran '.implode(' and ', $ran))
            .', and the project\'s npm configuration (engine-strict, usually in .npmrc) makes npm refuse any difference.';

        return $pin !== null
            ? $sentence.' The engine builds on the newest release of the Node major the project asks for, so a pin to one '
                ."exact version fails whenever a newer release ships. Allow a range in engines (for example \"^{$pin}\"), "
                .'or remove engine-strict=true from .npmrc.'
            : $sentence.' Make engines allow the Node version the project is built with, or remove engine-strict=true from .npmrc.';
    }

    /**
     * Disk, and owners an account cannot hold: its user namespace maps ids 0-65535 only, so restoring a higher one fails with
     * EINVAL, which Flutter blames on the network.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function resourceRules(): array
    {
        return [
            'disk-full' => [
                '/(no space left on device|ENOSPC|errno=28)/i',
                // The account's own limit stops a step with its own sentence and its quota fails with EDQUOT, so ENOSPC is the host's disk.
                static fn (): string => 'The build ran out of disk space because the server\'s disk is full. Free disk space on the server and deploy again.',
            ],

            // The account's own files fill its quota: every write as the account fails with EDQUOT, the root broker
            // handing its relay socket to the confined docker client included (dockerfiles/root-broker sandbox.Relay).
            'account-quota-full' => [
                '/(?:\bDisk quota exceeded\b|\bEDQUOT\b|\berrno[= ]122\b)/i',
                static fn (): string => 'The project has reached its disk limit or its file (inode) limit, so the account can '
                        .'take no more data or files and nothing could be written: the deploy stopped. Raise the project\'s '
                        .'disk limit or its inode limit, or remove files from the project, then deploy again.',
            ],

            'owner-id-out-of-range' => [
                '/(?:Cannot change ownership to uid (\d+), gid (\d+)|lchown ([^\n:]+)): invalid argument/i',
                static fn (array $m): string => (($m[1] ?? '') !== ''
                    ? "A file in the build is owned by uid {$m[1]}, gid {$m[2]}"
                    : 'A file in the build ('.trim($m[3]).') is owned by a user or group id').' '
                        .'that cannot exist in an account, which holds ids 0-65535 only. Extract archives '
                        .'without restoring their owner (tar --no-same-owner, or TAR_OPTIONS=--no-same-owner '
                        .'in the Dockerfile), or use an image whose files are owned by ids below 65536.',
            ],
        ];
    }

    /**
     * A JVM or V8 refusing to allocate inside the heap the engine sized, not the kernel killing a cgroup. Above out-of-memory, as one
     * Maven log can carry both, and above build-step-failed, as Maven ends on an unrelated successful reactor summary.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function heapRules(): array
    {
        return [
            'java-heap-space' => [
                '/(OutOfMemoryError:\s*Java heap space|java\.lang\.OutOfMemoryError'
                    .'|Java heap space\s*->|There is insufficient memory for the Java Runtime'
                    .'|Could not reserve enough space for \d+KB object heap)/i',
                static fn (): string => 'The Java build ran out of heap: the compiler was given less memory than this '
                        .'project needs. The build container had more to give — the heap is sized '
                        .'from it — so this is an engine limit, not the plan. The full build output '
                        .'is in the deploy log.',
            ],

            'node-heap-space' => [
                '/FATAL ERROR:\s*(?:Ineffective mark-compacts near heap limit'
                    .'|Reached heap limit|CALL_AND_RETRY_LAST Allocation failed)'
                    .'|JavaScript heap out of memory/',
                static fn (array $m, string $output = ''): string => self::nodeHeapSentence($output),
            ],
        ];
    }

    /**
     * Only a host build gets a heap the engine sized ({@see DindHostBuilder}); an image build's `RUN` steps see none of the
     * engine's NODE_OPTIONS (a compose `environment:` one reaches the running container only), so their heap is the one
     * the project's build sets, or Node's own default of about 4 GB. Their image build is held to the project's memory
     * limit as well ({@see InnerBuildLimit}), so that limit is the plan's, not the engine's. Told apart by BuildKit's
     * `#<step> <seconds> ` in front of V8's report, which a host build's raw output never carries.
     */
    private static function nodeHeapSentence(string $output): string
    {
        if (preg_match(self::NODE_HEAP_IN_IMAGE_BUILD, $output) !== 1) {
            return 'The Node build ran out of heap: the build was given less memory than this '
                .'project needs. The build container had more to give — the heap is sized '
                .'from it — so this is an engine limit, not the plan. The full build output '
                .'is in the deploy log.';
        }

        return 'The Node build in the project\'s image ran out of heap: it needs more JavaScript memory than its heap '
            .'limit, which is the --max-old-space-size the build sets, or Node\'s default of about 4 GB when it sets none. '
            .'The engine does not size the heap of an image build, and the image build is held to the project\'s memory '
            .'limit. Give the build step a larger heap (NODE_OPTIONS=--max-old-space-size=<MB>) that still fits the '
            .'project\'s memory limit, raising the limit if it does not, or make the build need less memory. The full '
            .'build output is in the deploy log.';
    }

    /**
     * A service's memory limit is taken from the project's, less what the engine keeps for the account, so raising the
     * project's is the remedy; the build's memory is another limit, which this is not.
     */
    private static function dependencyOutOfMemory(string $service, int $limitMb): string
    {
        return "The service {$service} ran out of memory and the kernel killed it"
            .($limitMb > 0 ? " at its {$limitMb} MB limit" : '')
            .', so its health check never passed and the application was not started. Raise the project\'s memory '
            .'limit (`memory_limit`): each service\'s limit is taken from it, less what the engine keeps for the '
            .'account. The full output is in the deploy log.';
    }

    /**
     * The kernel's own forms only: npm prints `killed: false` on any failure, the cgroup writes `out of memory` bare. A lone `Killed`
     * is a host build, which prints no exit code and runs outside the account's cgroup (one inside it is held by InnerBuildGuard).
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function outOfMemoryRules(): array
    {
        return [
            // The host build's memory.events showed a kill with its limit never reached (DindHostBuilder::SERVER_OOM_REPORT):
            // the server ran out, and the build was the first thing the kernel killed. Before out-of-memory, whose
            // remedies (DEPLOY_BUILD_MEMORY, the project's limit) would not help.
            'server-out-of-memory' => [
                '/(?:Out of memory: the server ran out of memory and the kernel killed'
                    .'|The server ran out of memory during the host build)/',
                static fn (): string => 'The server ran out of memory while this project was building, and the kernel '
                    .'stopped the build first, although the build was still within its own memory limit. The memory '
                    .'was in use by the server\'s other projects and builds at that moment, so raising the project\'s '
                    .'memory limit or DEPLOY_BUILD_MEMORY does not help. Deploy again when the server is less busy; '
                    .'if it keeps happening, the server needs more memory or fewer projects.',
            ],
            'out-of-memory' => [
                '/(exit code: 137|signal:\s*killed|OOMKilled'
                    .'|(?:ResourceExhausted:|did not complete successfully:)[^\n]*cannot allocate memory'
                    .'|out of memory'
                    .'|(?:task|process)\s+"?[\w\/.-]+"?\s+killed'
                    .'|^[ \t]*(?:\[ERROR\][ \t]+)?Killed[ \t]*$'
                    .'|oom-kill)/im',
                static function (array $m, string $output = ''): string {
                    $host = preg_match('/^\s*(?:\[ERROR\]\s+)?Killed\s*$/', $m[1]) === 1
                        || str_contains($output, 'host build container');
                    if (self::turbopackCompileKilled($output)) {
                        return $host
                            ? 'Next.js ran out of memory while Turbopack compiled the app, in the engine\'s build container, '
                                .'which is sized for the server (DEPLOY_BUILD_MEMORY, 8 GB or half its RAM by default), not by '
                                .'the plan. Turbopack keeps its working memory outside Node\'s heap, so the build\'s heap and CPU '
                                .'limits do not bound it, and a large app can need more than 8 GB. The server\'s administrator '
                                .'can raise DEPLOY_BUILD_MEMORY; raising the project\'s memory limit does not change it. The full '
                                .'build output is in the deploy log.'
                            : 'Next.js ran out of memory while Turbopack compiled the app. Turbopack keeps its working memory '
                                .'outside Node\'s heap, so the build\'s heap limit does not bound it. The build may use the '
                                .self::IMAGE_BUILD_MEMORY_CHOICE;
                    }

                    return $host
                        ? 'The build ran out of memory in the engine\'s build container, which is sized for '
                            .'the server (DEPLOY_BUILD_MEMORY, 8 GB or half its RAM by default), not by the plan. '
                            .'Raising the project\'s memory limit does not change it. The full build output is '
                            .'in the deploy log.'
                        : 'The build ran out of memory. It may use the '.self::IMAGE_BUILD_MEMORY_CHOICE;
                },
            ],
        ];
    }

    /**
     * The last Next.js banner names Turbopack and the build never got past `Creating an optimized production build`: the
     * kill came while Turbopack compiled, before page data, TypeScript or static generation, whose workers the engine sizes.
     */
    private static function turbopackCompileKilled(string $output): bool
    {
        if (preg_match_all('/^[^\n]*\bNext\.js v?\d[^\n(]*\((Turbopack|webpack)\b[^)\n]*\)/mi', $output, $banners) === 0
            || strcasecmp((string) end($banners[1]), 'Turbopack') !== 0) {
            return false;
        }
        $compile = strrpos($output, 'Creating an optimized production build');

        return $compile !== false && preg_match(
            '/Compiled successfully|Compiled with warnings|Collecting page data|Running TypeScript|Generating static pages/',
            substr($output, $compile)
        ) !== 1;
    }

    /**
     * Below out-of-memory: a Java build's frontend step usually failed by running the JVM out of memory, and only Maven's goal
     * failure reaches these.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function javaPluginRules(): array
    {
        return [
            'java-plugin-goal-failed' => [
                '/\[ERROR\] Failed to execute goal (com\.github\.eirslett|com\.diffplug\.spotless):[^\n]*/i',
                static fn (array $m): string => 'The Java build ran a frontend step that reported failures'
                        .' (the '.$m[1].' plugin). '
                        .'The full output is in the deploy log.',
            ],
            'java-license-check-failed' => [
                '/\[ERROR\] Failed to execute goal org\.apache\.rat:[^\n]*/i',
                static fn (): string => 'The Java build refused to continue over a missing license header (the Apache RAT '
                        .'plugin). The full output is in the deploy log.',
            ],
        ];
    }

    /**
     * A `-sys` crate's `CXX_... = None` is the image lacking a compiler, though it reads as the crate's fault. A build script
     * that probes pkg-config for a system library is the image lacking the library, and the probe names it (and its floor); the
     * generic build-script rule takes what the specific ones leave: scripts also panic on missing assets or inputs.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function rustRules(): array
    {
        return [
            'native-build-interrupted' => [
                '/^(?:CXX?_[A-Za-z0-9_-]+ = None|CC_FORCE_DISABLE = None)$/m',
                static fn (): string => 'A dependency has to be compiled from source and the build container had no C or '
                        .'C++ compiler to do it. The full output is in the deploy log.',
            ],

            // btls-sys/boring-sys with its `prefix-symbols` feature regenerates BoringSSL's symbol list with a Go program,
            // and the Rust build image has no Go new enough for BoringSSL's go.mod, so the project's own Dockerfile is the
            // answer.
            'rust-build-script-boringssl-prefix' => [
                '/could not generate BoringSSL\'s prefixed symbol list: (?:can\'t run go|cd [^\n]*exited with status)'
                    .'|go: errors parsing go\.mod:\s*\R[^\n]*invalid go version/i',
                static fn (): string => 'A dependency builds BoringSSL from source with its symbol-prefixing feature '
                        .'(`btls-sys`/`boring-sys`), and generating BoringSSL\'s symbol list runs a Go program: the Rust '
                        .'build image carries no Go, and the distribution\'s Go is older than BoringSSL\'s go.mod requires. '
                        .'Deploy the project from a Dockerfile that installs a current Go toolchain before the Rust build, '
                        .'or turn off the `prefix-symbols` feature of that dependency. The full output is in the deploy log.',
            ],

            // pkg-config-rs, as a `-sys` crate's build script reports it: the library's `.pc` file is not there at all, or
            // (older wording) the crate cannot find it. A host build runs as the account, so it cannot apt-get the library,
            // and the probe's own command line carries the version floor the crate asks for (`libheif >= 1.23`).
            'rust-build-script-system-library' => [
                self::RUST_PKG_CONFIG_PROBE,
                static function (array $m, string $output = ''): string {
                    $library = self::pkgConfigProbeLibrary($m);
                    $name = self::pkgConfigProbeCrate($m);
                    $crate = self::isProjectCrate($name)
                        ? "The project's Rust crate `{$name}`"
                        : "The Rust dependency `{$name}`";
                    $floor = self::pkgConfigVersionFloor($output, $library);
                    $installed = $floor === '' ? '' : self::pkgConfigInstalledVersion($output, $library);

                    // The library is there, only older than this crate version asks for (glib-sys 0.22 wants
                    // glib-2.0 >= 2.88, the image has 2.74): "it does not carry it" would send the user to install it.
                    if ($installed !== '') {
                        return "{$crate} needs the system library `{$library}` {$floor} or newer, and the Rust build "
                            ."image carries {$library} {$installed}: a host build runs as the account and cannot upgrade it. "
                            .'Use a version of the crate, or of the dependency that pulls it in, that accepts '
                            ."{$library} {$installed}, or deploy the project from a Dockerfile whose base image provides "
                            ."{$library} {$floor} or newer.";
                    }

                    if ($floor === '') {
                        return "{$crate} needs the system library `{$library}` with its development headers, and the Rust "
                            .'build image does not carry it: a host build runs as the account and cannot install packages. '
                            .'Deploy the project from a Dockerfile that installs it before the build, or drop the crate '
                            .'feature that needs it.';
                    }

                    return "{$crate} needs the system library `{$library}` {$floor} or newer with its development headers, and "
                        .'the Rust build image does not carry it: a host build runs as the account and cannot install '
                        ."packages. Deploy the project from a Dockerfile that installs {$library} {$floor} or newer before "
                        .'the build, or drop the crate feature that needs it.';
                },
            ],

            // `PYO3_CONFIG_FILE` set in the project's `.cargo/config.toml` `[env]` to an uncommitted file its own tooling
            // writes, and pyo3-build-config refuses to guess without it. A Rust deploy runs cargo only, so the file never
            // exists.
            'rust-build-script-pyo3-config-missing' => [
                '/failed to open PyO3 config file at (\S+)/',
                static function (array $m): string {
                    $path = (string) preg_replace('#^/app/#', '', $m[1]);

                    return "The project's Cargo configuration sets `PYO3_CONFIG_FILE` to `{$path}`, a file the repository "
                        .'does not contain: the project generates it with its own setup step before cargo runs, and a '
                        .'Rust deploy runs cargo only. Commit the generated file, deploy from a Dockerfile that runs that '
                        .'step before `cargo build`, or deploy the part of the repository that runs as a server without '
                        .'the Python bindings.';
                },
            ],

            // A build script that reads what the project's own frontend build wrote instead of running it. Node in the
            // image does not help: the script expects the output to exist.
            'rust-build-script-frontend-not-built' => [
                '/failed to run custom build command[\s\S]*?(?:Missing \S*frontend\/\S*(?:index\.html|out\b)'
                    .'|\S*\bdist\/index\.html\b[^\n]*?\b(?:bun|npm|pnpm|yarn)(?: --prefix \S+)? run build\b'
                    .'|frontend (?:dependency|dependencies) \S+ (?:is|are) missing'
                    .'|(?:npm|pnpm|yarn) (?:--prefix \S+ )?(?:ci|install) before (?:invoking Cargo|building) \S+)/i',
                static fn (): string => "The project's Rust build script needs its own frontend build to have run "
                        .'before cargo: it reads the built files, or expects node_modules to be there already. The Rust '
                        .'build runs cargo only, so that step never happened. Deploy the project from a Dockerfile that '
                        .'installs the frontend dependencies and builds them before `cargo build`, or commit the built '
                        .'files if the project looks for them in the checkout.',
            ],

            // A build script that checks for a program of its own (`which("tailwindcss")` and bails with
            // `Error: tailwindcss not found in PATH (required)`): the generic rule quotes only a panic, so this
            // failure named no cause at all.
            'rust-build-script-tool-not-found' => [
                '/failed to run custom build command for `([^`]+)`(?:(?!failed to run custom build command)[\s\S])*?'
                    .'^[ \t]*(?:Error:[ \t]*)?([A-Za-z0-9_.+-]+) not found in PATH\b/mi',
                static function (array $m): string {
                    $crate = preg_match('/\(\/[^)]*\)\s*$/', $m[1]) === 1
                        ? "The project's Rust crate `{$m[1]}`"
                        : "The Rust dependency `{$m[1]}`";
                    $tool = $m[2];

                    return "{$crate} runs `{$tool}` in its build script, and the Rust build image does not carry it: "
                        .'a host build runs as the account and cannot install it. Deploy the project from a Dockerfile '
                        ."that installs `{$tool}` before `cargo build`, or change the project's build script so it does "
                        .'not need it. The full output is in the deploy log.';
                },
            ],

            'rust-build-script-failed' => [
                '/error: failed to run custom build command for `([^`]+)`/',
                static function (array $m, string $output = ''): string {
                    $crate = preg_match('/\(\/[^)]*\)\s*$/', $m[1]) === 1
                        ? "The project's Rust crate `{$m[1]}`"
                        : "The Rust dependency `{$m[1]}`";
                    $after = (string) strstr($output, $m[0]);
                    $said = self::buildScriptPanic($after !== '' ? $after : $output);
                    $said = $said === null ? '' : ' It said: '.rtrim(self::clip($said), '.').'.';

                    return "{$crate} could not be built: its build script failed.{$said}"
                        .' The full output is in the deploy log.';
                },
            ],

            // rustc's link step, not the project's code: `error: linking with `cc` failed`, then GNU ld's "cannot find
            // -lpcap" or lld's "unable to find library -lpcap". cargo still ends with "could not compile", which would
            // blame the project's own code for a system library the build image does not carry.
            'rust-link-system-library' => [
                '/linking with `[^`]+` failed[\s\S]*?(?:cannot find|unable to find library) -l([A-Za-z0-9_][A-Za-z0-9_+.-]*)/',
                static fn (array $m): string => "The Rust build cannot link the system library `{$m[1]}` (`-l{$m[1]}`): the "
                        .'build image does not carry it. Deploy the project from a Dockerfile that installs the library\'s '
                        ."development package before the build (on Debian, usually `lib{$m[1]}-dev`), or drop the crate "
                        .'feature that needs it. The full output is in the deploy log.',
            ],

            // A `[[bench]]`, `[[bin]]`, `[[example]]` or `[[test]]` entry whose source file the repository does not have:
            // cargo refuses to read Cargo.toml before building anything (draftscope, draftspiral: a bench declared with no file).
            'rust-manifest-target-missing' => [
                '/^error: Cargo\.toml: can\'t find `([^`]+)` (bench|bin|example|test) at `([^`]+)`(?: or `([^`]+)`)?/m',
                static function (array $m): string {
                    $paths = ($m[4] ?? '') !== '' ? "`{$m[3]}` nor `{$m[4]}`" : "`{$m[3]}`";

                    return "The project's Cargo.toml declares a `{$m[1]}` {$m[2]} target, but the repository has no {$paths}: "
                        .'cargo cannot read the manifest, so nothing is built. Add that file, point the entry at the real one '
                        ."with `{$m[2]}.path`, or remove the `[[{$m[2]}]]` entry from Cargo.toml, then deploy again. A "
                        .'Dockerfile deploy that runs cargo fails the same way. The full output is in the deploy log.';
                },
            ],

            'rust-compile-failed' => [
                '/error: could not compile `([^`]+)`/',
                static fn (array $m): string => "The project's Rust code does not compile: `{$m[1]}`. The full output is in the "
                        .'deploy log.',
            ],
        ];
    }

    /**
     * Above base-image-unavailable, which would claim them: a truncated layer from a registry mirror that filled its disk, and an
     * uppercase first component, which the daemon reads as a registry host and fails to look up; and a registry lookup DNS
     * did not answer, above the entrypoint rule that would quote compose's "git" warning printed beside it.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function registryRules(): array
    {
        return [
            'registry-rate-limited' => [
                '/(toomanyrequests|429 Too Many Requests)/i',
                static fn (): string => 'Docker Hub temporarily refused further downloads because of its rate limit. Try again in a few minutes.',
            ],

            'layer-digest-mismatch' => [
                '/unexpected commit digest/i',
                static fn (): string => 'A downloaded image layer arrived corrupted — the host or its registry mirror '
                        .'delivered a damaged copy. This is a problem on the host, not in the project; '
                        .'retrying the deploy usually works.',
            ],

            'image-reference-invalid' => [
                '/(?:failed to resolve reference "([^"\n]+)"'
                    .'|invalid reference format: repository name \(([^)\n]+)\) must be lowercase)/i',
                static function (array $m): ?string {
                    if (($m[2] ?? '') !== '') {
                        return "The image name \"{$m[2]}\" is not valid: Docker image names must be lowercase.";
                    }
                    $host = self::uppercaseRegistryHost($m[1]);
                    if ($host === null) {
                        return null;
                    }

                    return "The image name \"{$m[1]}\" is not valid: Docker image names must be lowercase, "
                        ."so \"{$host}\" was read as the address of a registry, which does not exist. "
                        .'The file that names it has to say "'.self::lowercaseRepository($m[1]).'".';
                },
            ],

            'build-dns-unavailable' => [
                self::DNS_LOOKUP_FAILURE,
                static fn (array $m, string $output = ''): string => self::dnsFailure($m[1], $m[2], $m[3], $output),
            ],

            // An `image:` Docker cannot parse: a tag left empty by an unset variable, or a placeholder where a
            // digest belongs (`@sha256:replace-with-…`). Above base-image-unavailable, which would call it a
            // missing base image. The preflight (`ComposeImageRefs::message()`) refuses the same file earlier
            // in its own words, kept as they are; this rule only names the failure for telemetry.
            'compose-image-unusable' => [
                '/unable to get image \'([^\'\n]+)\': Error response from daemon: invalid reference format'
                    .'|The compose file names (?:\d+|an?) images? Docker cannot use[\s\S]*?and deploy again\./',
                static function (array $m): string {
                    // The preflight's own words: it named the service and the variable already.
                    if (($m[1] ?? '') === '') {
                        return $m[0];
                    }
                    $ref = trim($m[1]);
                    $advice = 'Set the value, or give the image a complete name (a repository plus a tag '
                        .'or a digest), and deploy again.';
                    if (str_contains($ref, '@sha256:') && preg_match('/@sha256:[0-9a-f]{64}$/i', $ref) !== 1) {
                        return "The compose file asks for the image \"{$ref}\": the part after the @ is a "
                            .'placeholder where a sha256 digest of 64 hex characters belongs, which is what '
                            ."a repository's .env.example often ships. {$advice}";
                    }
                    if (str_ends_with($ref, ':')) {
                        return "The compose file asks for the image \"{$ref}\": its tag is empty, which "
                            ."happens when the variable behind it is not set in the project's environment. "
                            .$advice;
                    }

                    return "The compose file asks for the image \"{$ref}\", which Docker cannot use: a "
                        ."reference needs a repository plus a tag or a digest. {$advice}";
                },
            ],
        ];
    }

    /**
     * A lookup Go's resolver made and DNS did not answer. With no nameserver in resolv.conf Go asks 127.0.0.1:53 and
     * [::1]:53, so a refusal there means the process that looked the name up had no DNS server at all.
     */
    private static function dnsFailure(string $host, string $server, string $said, string $output): string
    {
        $subject = self::lookedUpFor($output);
        $lead = $subject === null ? "The build could not look up {$host}" : "{$subject} could not be downloaded: the build could not look up {$host}";

        if (self::isResolverFallback($server, $said)) {
            return "{$lead}, because no DNS server was configured where it was looked up: Go fell back to {$server}:53, "
                .'where none listens. This is a fault on the server, not in the project, and deploying again will not '
                .'help until it is fixed. Images from Docker Hub are not affected, as they come through the server\'s '
                .'registry mirror.';
        }

        return "{$lead}: the DNS server at {$server} answered \"".self::clip(trim($said)).'". This is a DNS problem on '
            .'the server, not in the project; deploy again, and if it repeats, the server\'s DNS needs fixing.';
    }

    private static function isResolverFallback(string $server, string $said): bool
    {
        return in_array($server, ['127.0.0.1', '[::1]'], true)
            && preg_match('/cannot assign requested address|connection refused|network is unreachable/i', $said) === 1;
    }

    /**
     * The base image whose metadata BuildKit was loading when the lookup failed, as its error block names it, else the
     * repository of the registry token it was fetching; compose prints only the latter on stderr.
     */
    private static function lookedUpFor(string $output): ?string
    {
        foreach (['/>\s*\[[^\]\n]*\]\s*load metadata for (\S+?):?\s*$/m', '/failed to resolve source metadata for (\S+?):\s/i'] as $pattern) {
            if (preg_match($pattern, $output, $m) === 1) {
                return 'The base image '.preg_replace('#^docker\.io/(?:library/)?#', '', $m[1]);
            }
        }
        if (preg_match('/token\/?\?scope=repository(?:%3A|:)([^&"\s]+?)(?:%3A|:)pull&service=([^&"\s]+)/i', $output, $m) === 1) {
            return 'The image '.rawurldecode($m[2]).'/'.rawurldecode($m[1]);
        }

        return null;
    }

    /**
     * Above base-image-unavailable: compose first pulls a tag it builds locally and prints a benign not-found, so a real failure after
     * it must win. runc's PATH search skips a non-executable file; exit 0 is a finished one-shot and 137 is out-of-memory's.
     * BuildKit's warning that git is missing from its own PATH says the same words on any build of a context without git.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function containerStartRules(): array
    {
        return [
            // Compose builds through bake, which refuses a `build.dockerfile` or `build.context` outside the project's
            // folder unless the CLI grants `--allow=fs.read=…`, a flag no PanelAlpha user can pass.
            'compose-build-outside-project' => [
                '/additional privileges requested: pass "--allow=fs\.read=([^"\n]+)"/',
                static fn (array $m): string => 'The compose file builds from outside the project: a service\'s '
                        ."`build.context` or `build.dockerfile` points at `{$m[1]}`, which the build may not read. Keep the "
                        .'Dockerfile and the build context inside the project and deploy again.',
            ],
            'bind-file-missing' => [
                '#mount src=/home/[^/\s]+/project/([^,\s]+), dst=([^,\s]+),[^\n]*?not a directory: Are you trying to mount a directory onto a file'
                    .'|^The compose file binds `[^`\n]+`(?: onto `[^`\n]+`)?, and the project has no [^\n]*#im',
                static fn (array $m): string => ($m[1] ?? '') === '' ? $m[0] : "The compose file binds `{$m[1]}` onto `{$m[2]}`, and the repository has no `{$m[1]}`: "
                        .'Docker created a directory in its place, which cannot be mounted over a file. The project expects '
                        ."that file to be created before it starts; add `{$m[1]}` to the project (often by copying an example "
                        .'the repository ships), then deploy again.',
            ],
            'container-entrypoint-missing' => [
                // Neither BuildKit's warning nor cmd/go reaching for git to fetch a module ({@see goRules()}) is a container's start.
                '/^(?![^\n]*(?:commit information was not captured|failed to execute git version))[^\n]*?exec:\s*"?([^"\n:]+)"?:\s*executable file not found/im',
                static fn (array $m, string $output): ?string => self::imageBuildFailed($output) ? null
                    : "The application's container could not start: its entrypoint ({$m[1]}) was not "
                        .'found in the image, or is not executable (chmod +x). The full output is in the deploy log.',
            ],
            'container-command-missing' => [
                '/Error response from daemon: no command specified/i',
                static fn (): string => "The image built from the repository's Dockerfile has no start command: neither the "
                        .'stage it builds nor its base image sets CMD or ENTRYPOINT, so Docker has nothing to run. A Dockerfile '
                        .'that ends in `FROM scratch` usually only packages files or binaries for `docker build --output` and is '
                        .'not a service. Add a CMD (or ENTRYPOINT) that starts the application\'s web server on its port, then '
                        .'deploy again.',
            ],
            'container-entrypoint-not-executable' => [
                '/exec:?\s*"?([^"\s:]+)"?:\s*permission denied/i',
                static fn (array $m): string => "The application's container could not start: its entrypoint ({$m[1]}) is not "
                        .'executable. Give it the execute bit (chmod +x, or RUN chmod +x in the Dockerfile). '
                        .'The full output is in the deploy log.',
            ],
            'container-start-failed' => [
                '/(?:dependency failed to start:[^\n]*?exited \((\d+)\)'
                    .'|service "[^"]+" didn.?t complete successfully:? (?:exit|exit code) (\d+)'
                    .'|\bcontainer \S+ exited \((\d+)\))/i',
                static function (array $m): ?string {
                    $code = ($m[1] ?? '') ?: (($m[2] ?? '') ?: ($m[3] ?? ''));
                    if ($code === '' || $code === '0' || $code === '137') {
                        return null;
                    }

                    return "A container this project runs exited with code {$code} before the "
                        .'application came up. The full output is in the deploy log.';
                },
            ],
        ];
    }

    /**
     * The account daemon's libnetwork socket not answering stops every RUN step (BuildKit's trailing EOF says nothing), and a daemon
     * that goes away mid-build leaves only that EOF: both are the server's. A FROM build argument with no default, as the base
     * image or in `--platform=linux/${ARCH}`, is one only the repository's CI passes, refused before anything is pulled. A stage
     * image with more than one layer cannot be mounted as a directory (see stage-mount-refused): the account's Docker mounts it
     * with `userxattr` over its own overlay-backed store, which the kernel refuses with `invalid argument`.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function buildDaemonRules(): array
    {
        return [
            'stage-mount-refused' => [
                '/error mounting "overlay" to rootfs at "\/([^"]+)": mount src=overlay[^\n]*containerd\.snapshotter\.v1\.overlayfs/',
                static fn (array $m): string => "A build step asked to mount a build stage as a directory (/{$m[1]}) and the account's "
                        .'Docker refused it: a stage image with more than one layer cannot be mounted that way inside the '
                        .'account, though the kernel also refuses the mount itself. `RUN --mount=from=<stage>` needs the '
                        .'mount; `COPY --from=<stage> <source> <destination>` copies the files instead and does not, so '
                        .'use it for a multi-layer stage. This is a limit of the account environment, not of the project.',
            ],

            'build-daemon-fault' => [
                '/error running prestart hook[^\n]*libnetwork\/\S+\.sock/',
                static fn (): string => "The account's Docker daemon could not start a build container: its network controller did "
                        .'not answer. This is a fault on the server, not in the project; deploy again, and if it '
                        ."repeats, the account's Docker needs restarting.",
            ],

            'build-daemon-lost' => [
                '/failed to receive status: rpc error[^\n]*?(?:error reading from server|transport is closing|connection reset by peer)/i',
                static fn (): string => "The account's Docker daemon stopped answering while the image was built: the build's "
                        .'status stream ended with a transport error instead of a failed step. Nothing in the project '
                        ."caused it — the account's Docker, or the host under it, went away mid-build. Deploy again, and "
                        .'if it repeats restart Docker on the server; a small host that keeps losing its daemon mid-build '
                        .'is short of memory. The full build output is in the deploy log.',
            ],

            'build-arg-unset' => [
                '/base name \(\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?\) should not be blank'
                    .'|failed to parse platform [^\s:]*\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?[^\s:]*: "" is an invalid component/',
                static function (array $m): string {
                    if (($m[2] ?? '') !== '') {
                        return "The project's Dockerfile names its platform with the build argument {$m[2]} (FROM --platform=.../\${{$m[2]}}), "
                            ."which has no default: it only builds when the project's own tooling passes --build-arg {$m[2]}=..., "
                            .'and nothing in the repository supplies it. It needs a default in the Dockerfile, or BuildKit\'s own '
                            .'$TARGETARCH in its place, or a PanelAlpha recipe that sets build_args.';
                    }

                    return "The project's Dockerfile starts FROM the build argument {$m[1]}, which has no default: it only "
                        ."builds when the project's own tooling passes --build-arg {$m[1]}=..., and nothing in the "
                        .'repository supplies it. It needs a PanelAlpha recipe that sets build_args, or a default '
                        .'in the Dockerfile.';
                },
            ],
        ];
    }

    /**
     * A `test -n "$ARG"` guard heading a RUN that printed nothing: the argument only the project's own build script passes, or the
     * `curl -s` it guards failing silently. Last before the last resort, since the same guard heads build steps whose own failure
     * a specific rule above already names.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function buildArgGuardRules(): array
    {
        return [
            'build-arg-guard-unset' => [
                '/process "\/bin\/sh -c (?:test -n|\[ -n) \\\\?"?\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?\\\\?"?[^\n]*?" did not complete successfully: exit code: 1/',
                static fn (array $m): string => "A build step headed by `test -n \"{$m[1]}\"` failed at once, with no output of its own: either the "
                        ."build argument {$m[1]} had no value (this Dockerfile only builds when the project's own "
                        ."tooling passes --build-arg {$m[1]}=..., and nothing here supplies it) or the command it "
                        .'guards failed silently, as `curl -s` does. Give the argument a default or set it under '
                        ."`build_args` in a panelalpha.yaml, and drop curl's `-s` so a download failure prints its reason.",
            ],
        ];
    }

    /**
     * Docker Hub's `pull access denied` is left to base-image-unavailable, as it says that for a missing repository too. That rule
     * skips the benign pull of a tag the same log builds ({@see tagBuiltLocally()}) and keeps one slug for telemetry's history.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function baseImageRules(): array
    {
        return [
            'base-image-unauthorized' => [
                self::REGISTRY_REFUSAL,
                static fn (array $m, string $output = ''): ?string => self::registryRefusal($output),
            ],

            'base-image-rebuild-failed' => [
                '/The base image (\S+) is not on this server; rebuilding it failed\.\s*([\s\S]+)/',
                static fn (array $m): string => self::rebuiltBaseImage($m[1], $m[2]),
            ],

            'base-image-not-found' => [
                self::REGISTRY_ERROR,
                static fn (array $m, string $output = ''): ?string => self::missingPublicBaseImage($output),
            ],

            'base-image-unavailable' => [
                self::REGISTRY_ERROR,
                static fn (array $m, string $output = ''): ?string => self::baseImageFailure($output),
            ],
        ];
    }

    /**
     * An end-of-life release whose archive dropped its packages, which the generic exit code never named, apt unable to
     * reach the mirror at all, apt naming packages its lists do not carry, node-gyp failing to fetch the Node headers
     * ahead of the toolchain rule whose `gyp ERR!` it also prints, and a JS package manager that could not download a
     * dependency at all — after the headers rule, which owns the same codes under `gyp ERR!`.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function packageDownloadRules(): array
    {
        return [
            'github-rate-limited' => [
                '/API rate limit exceeded for [^\n]+/i',
                static fn (): string => "A dependency's install script downloads a file from GitHub's API while the project is "
                        ."built, and GitHub refused it: the server's address has used up the anonymous quota GitHub allows "
                        .'per hour, which every project on the server shares. Deploying again after that quota resets (within '
                        .'the hour) usually works, and a build that hands the script a GitHub token is not rate-limited '
                        .'(`youtube-dl-exec` reads GITHUB_TOKEN).',
            ],

            'package-archive-gone' => [
                '/(E: Failed to fetch \S+\s+404\s+Not Found|Could not resolve host: mirrorlist\.centos\.org|'
                    .self::RELEASE_FILE_GONE_LINE.')/i',
                static fn (array $m, string $output = ''): ?string => self::packageArchiveGone($output),
            ],

            // The mirror answered nothing at all: every source apt tried timed out or was refused, so the install then
            // reports the packages as "unable to locate". Distinct from
            // package-archive-gone, where the mirror answers 404 because the release is end of life.
            'apt-mirror-unreachable' => [
                // apt's own wording only: an app's `could not connect to redis` or Vite's `Could not resolve '../x'`
                // is not the mirror, so the host is apt's `name:port (address)` or a quoted host name.
                '/Could not connect to [\w.-]+:\w+ \('
                    .'|Unable to connect to [\w.-]+:\w+:'
                    .'|(?:Could not resolve|Temporary failure resolving) \'[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+\''
                    .'|Unable to initiate the connection to \S+'
                    .'|Failed to fetch \S+\s+(?:Connection timed out|Connection refused|Network is unreachable)'
                    .'|Some index files failed to download/',
                static fn (): string => "The build could not download the base image's package lists: apt could not connect "
                        ."to the distribution's mirror, and every source it tried timed out or was refused. The "
                        ."project's Dockerfile is not at fault, this is the build's network: deploy again, and if it "
                        ."keeps failing the server cannot reach the distribution's mirror.",
            ],

            // apt read the base image's own lists and still has no such package: the names belong to another
            // distribution release (an Ubuntu package on a Debian image), or the install step runs before apt-get update.
            'apt-package-not-in-release' => [
                '/E: (?:Package \'[^\']+\' has no installation candidate|Unable to locate package [\w.+-]+)/',
                static fn (array $m, string $output = ''): string => self::aptMissingPackages($output),
            ],

            'native-build-headers-download-failed' => [
                '/gyp ERR! stack .*?\b(ConnectTimeoutError|ETIMEDOUT|EAI_AGAIN|ECONNRESET|ECONNREFUSED|ENOTFOUND|ENETUNREACH|EHOSTUNREACH|socket hang up)\b/i',
                static function (array $m, string $output = ''): string {
                    $url = preg_match('/gyp http GET (https?:\/\/\S+)/i', $output, $get) === 1 ? " ({$get[1]})" : '';

                    return 'A dependency compiles a native addon during install, and node-gyp could not download '
                        ."the Node.js headers it needs{$url}: the request failed with {$m[1]}. The build image "
                        .'has its toolchain; this is a network failure during the build. Deploy again; if it '
                        .'keeps failing, the server cannot reach that address.';
                },
            ],

            'google-fonts-download-failed' => [
                '/(?:Can\'t resolve \'@vercel\/turbopack-next\/internal\/font\/google\/font\''
                    .'|at <unknown> \(\[next\]\/internal\/font\/google\/[a-z0-9_]+\.module\.css'
                    .'|Failed to fetch (?:font )?`[^`\n]+`)/',
                static function (array $m, string $output = ''): string {
                    $fonts = self::googleFonts($output);
                    $named = $fonts === [] ? '' : ' ('.implode(', ', $fonts).')';

                    return "The build downloads its Google Fonts through next/font/google{$named}, and the download "
                        .'from fonts.googleapis.com or fonts.gstatic.com failed, so Next.js could not resolve the font '
                        .'files. This is a network failure during the build, not a fault in the project. Deploy again; '
                        .'if it keeps failing, the server cannot reach Google Fonts, and the project can ship the font '
                        .'files itself with next/font/local.';
                },
            ],

            'dependency-download-failed' => [
                self::DEPENDENCY_DOWNLOAD_FAILURE,
                static fn (array $m, string $output = ''): string => self::dependencyDownloadFailure($output),
            ],

            'package-registry-auth-required' => [
                '/npm (?:error|ERR!) code (E401|ENEEDAUTH)\b|(ERR_PNPM_FETCH_401)\b|HTTP status client error \((401) Unauthorized\)/',
                static fn (array $m, string $output = ''): string => self::registryLoginRequired(
                    ($m[1] ?? '') !== '' ? $m[1] : ((($m[2] ?? '') !== '') ? $m[2] : 'HTTP 401'),
                    $output
                ),
            ],
        ];
    }

    /**
     * The families a failed next/font/google build names: Turbopack in its module paths (`noto_sans_arabic_6296071f.module.css`),
     * webpack between backticks.
     *
     * @return list<string>
     */
    private static function googleFonts(string $output): array
    {
        $fonts = [];
        if (preg_match_all('/\[next\]\/internal\/font\/google\/([a-z0-9_]+)_[0-9a-f]{8}\.module\.css/', $output, $m) > 0) {
            foreach ($m[1] as $slug) {
                $fonts[] = ucwords(str_replace('_', ' ', $slug));
            }
        }
        if (preg_match_all('/Failed to fetch (?:font )?`([^`\n]+)`/', $output, $m) > 0) {
            array_push($fonts, ...$m[1]);
        }

        return array_slice(array_values(array_unique($fonts)), 0, 4);
    }

    /**
     * A dependency the install could not download. The address is the project's own — a lockfile writes every `resolved`
     * URL and `.npmrc` may set a registry — so the sentence names it, because a mirror this server cannot reach is the
     * one thing the project can change.
     */
    private static function dependencyDownloadFailure(string $output): string
    {
        $url = null;
        $reason = '';
        if (preg_match('/request to (https?:\/\/\S+?) failed, reason: ([^\n]*)/i', $output, $m) === 1
            || preg_match('/error An unexpected error occurred: "(https?:\/\/[^"\n]+?):\s*([A-Z_]+)"/i', $output, $m) === 1) {
            $url = rawurldecode($m[1]);
            $reason = trim($m[2], " \t.\"'");
        }

        $host = $url === null ? '' : (string) parse_url($url, PHP_URL_HOST);
        $package = $url === null ? null : self::downloadedPackage($url);
        $what = $package === null ? 'A dependency' : "The dependency {$package}";
        $from = $host === '' ? '' : " from {$host}";
        $failed = $reason === '' ? 'could not be downloaded' : "could not be downloaded ({$reason})";

        if ($host === '' || $host === 'registry.npmjs.org') {
            return "{$what}{$from} {$failed}. This is a network failure during the install, not a statement about the "
                .'project: deploy again, and if it keeps failing the server cannot reach that address.';
        }

        return "{$what}{$from} {$failed}. That registry is the one the project's own lockfile (or `.npmrc`) names, "
            .'not one the engine picked, and the install reads its addresses as written — so a mirror this server cannot '
            .'reach fails every deploy. Deploy again if the connection dropped once; if it keeps failing, point the '
            .'lockfile at a registry the server can reach (delete `package-lock.json`, run `npm install`, commit the result).';
    }

    /**
     * The package a failed download addressed: a tarball path (`@scope/name/-/name-1.2.3.tgz` is `@scope/name`), or the
     * metadata path that is the package itself (one segment, or two when scoped); null when the path says neither.
     */
    private static function downloadedPackage(string $url): ?string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $marker = strpos($path, '/-/');
        if ($marker !== false) {
            $path = substr($path, 0, $marker);
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== ''));
        $package = match (count($segments)) {
            1 => $segments[0],
            2 => str_starts_with($segments[0], '@') ? $segments[0].'/'.$segments[1] : null,
            default => null,
        };

        return $package === null ? null : "`{$package}`";
    }

    /**
     * A registry that wants a login: the address is the project's own, from its lockfile's `resolved` URLs or its `.npmrc`,
     * and a build gets no registry credentials, so the anonymous install is refused. npm's E401 names no URL at the default
     * log level; pnpm (10's `ERR_PNPM_FETCH_401 GET <url>`, 12's `Failed to fetch metadata from <url>`) does, and its host
     * is named.
     */
    private static function registryLoginRequired(string $code, string $output): string
    {
        $host = '';
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/\b401\b|Unauthorized/i', $line) === 1
                && preg_match('#(?:GET|PUT|fetch \S+ from)\s+(https?://[^\s:/]+)#i', $line, $u) === 1) {
                $host = (string) parse_url($u[1], PHP_URL_HOST);
                break;
            }
        }
        $registry = $host === '' ? 'A package registry the install reads from' : "The package registry {$host}";

        return "{$registry} refused to serve the project's dependencies without a login ({$code}). That is the project's "
            .'own setup: its lockfile\'s resolved URLs or its .npmrc point the install at a private registry or send it a '
            .'token, and a deploy has no registry credentials. Point the project at a public '
            .'registry — delete the lockfile, run the install against registry.npmjs.org and commit the result — and '
            .'remove the private registry or _authToken line from .npmrc.';
    }

    /**
     * Webpack 4 hashes with MD4, which OpenSSL 3 refuses. Vite+ runs only with the vite-plus-core its own release names. A
     * native addon needs toolchain evidence, not a bare `gyp ERR!` or the `node-gyp rebuild` pnpm (running install scripts by
     * default since 10) echoes for installs that succeed. A package the project never declared is the file's own import, which
     * Node names exactly. A dependency that builds a whole program in its `postinstall` names its own tools:
     * `redis-memory-server`'s make harness stops with `Cannot find python3 interpreter` and calls `cmake`, so a shell saying the
     * tool is not there is the same missing toolchain.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function nodeBuildRules(): array
    {
        return [
            // Ahead of the install rules, because `missing-package-at-runtime` takes only the CommonJS wording; this one
            // is the ESM form a build's config or a running app prints, with the package and the file it came from.
            'undeclared-package-import' => [
                '/Error \[ERR_MODULE_NOT_FOUND\]: Cannot find package [\'"]([^\'"]+)[\'"] imported from (\S+)/',
                static fn (array $m): string => 'The project imports `'.$m[1].'` in `'.self::importingFile($m[2]).'`, but nothing installed '
                        .'provides it — usually because package.json does not declare it. Add it to package.json '
                        .'(devDependencies for a build-only tool), commit package.json and the lockfile, and deploy '
                        .'again: `npm install --save-dev '.$m[1].'`.',
            ],
            'webpack4-openssl-unsupported' => [
                '/ERR_OSSL_EVP_UNSUPPORTED|error:0308010C:digital envelope routines::unsupported/',
                static fn (): string => 'The build uses webpack 4 (react-scripts 4 or older, Vue CLI 4, laravel-mix 5), which Node 17 '
                        .'and newer refuse to run without the OpenSSL legacy provider. Upgrade the build toolchain '
                        .'to webpack 5, or set NODE_OPTIONS=--openssl-legacy-provider for the build.',
            ],
            'vite-plus-core-mismatch' => [
                '/Expected @voidzero-dev\/vite-plus-core@([^\s,]+), but found @voidzero-dev\/vite-plus-core@([^\s,]+) at /',
                static fn (array $m): string => "Vite+ refuses to build: the project's vite-plus needs @voidzero-dev/vite-plus-core "
                        ."{$m[1]}, but its lockfile aliases vite to @voidzero-dev/vite-plus-core {$m[2]}. An automated "
                        .'dependency bump (Dependabot, Renovate) usually updates vite-plus and leaves the vite alias behind. '
                        ."Set the alias to the same version (`vite: npm:@voidzero-dev/vite-plus-core@{$m[1]}` in "
                        .'pnpm-workspace.yaml or package.json), run `vp migrate && vp install`, commit the updated '
                        .'lockfile, and deploy again.',
            ],
            'bun-native-addon-failed' => [
                '/error: install script from "([^"]+)" exited with \d+/',
                static function (array $m, string $output = ''): ?string {
                    if (! str_contains($output, 'gyp ')) {
                        return null;
                    }
                    $node = preg_match('/gyp info using node@(\d+)\./', $output, $v) === 1 ? "Node {$v[1]}" : 'its own Node version';

                    return "Bun could not build the native dependency {$m[1]}: Bun builds it for {$node}, for which "
                        ."{$m[1]} has no prebuilt binary. If the project uses npm, delete bun.lockb (or bun.lock) from "
                        ."the repository; if it uses Bun, upgrade {$m[1]} to a release that supports {$node}.";
                },
            ],
            'native-build-toolchain-missing' => [
                '/(Could not find any Python installation to use|node-gyp: (?:command )?not found'
                    .'|gyp ERR! stack Error: not found: (?:make|g\+\+|gcc|cc|c\+\+)\b'
                    .'|(?:cmake|python3?): (?:command )?not found|Cannot find python3? interpreter'
                    .'|make(?:\[\d+\])?: (?:g\+\+|gcc|cc|c\+\+): (?:Command not found|No such file or directory))/i',
                // Both routes: a compose or dockerfile project builds its own image, where the image a
                // panelalpha.yaml names is not used, and those are the projects that still reach this rule.
                static fn (): string => 'A dependency has to be compiled during install, and this build image has no '
                        .'Python, C or CMake toolchain for it. Add the missing tools where the build runs, in the '
                        ."project's own Dockerfile when it builds one or in an image a panelalpha.yaml names. "
                        .'Or use a release of this dependency that ships a prebuilt binary.',
            ],
            'vite-unresolved-import' => [
                '/(?:Could not resolve|Failed to resolve import) [\'"][^\'"\n]+[\'"]/',
                static function (array $m, string $output = ''): ?string {
                    $found = self::unresolvedImport($output);
                    if ($found === null) {
                        return null;
                    }
                    [$module, $file] = $found;
                    if (! str_starts_with($module, '.') && ! str_starts_with($module, '/')) {
                        return null;
                    }

                    return "The Vite build cannot resolve `{$module}`, which `{$file}` imports: that file is not in the "
                        .'image the build runs in. The Dockerfile copies only part of the repository into its build '
                        .'stage, so an import that leaves the copied directory — or a file its COPY list leaves out, '
                        .'or .dockerignore excludes — has nothing to resolve. Copy it into the image where the import '
                        .'expects it, or build the image from the repository root, then deploy again.';
                },
            ],
            'vite-unloadable-dependency' => [
                '/\[UNLOADABLE_DEPENDENCY\] Could not load \S+/',
                static function (array $m, string $output = ''): ?string {
                    $found = self::unloadableDependency($output);
                    if ($found === null) {
                        return null;
                    }
                    [$path, $importer] = $found;
                    $imports = $importer === null ? '' : ", which `{$importer}` imports";

                    return "The Vite build cannot load `{$path}`{$imports}: no such file is in the image the build "
                        .'runs in. A file like this is usually generated before the build — listed in .gitignore and '
                        .'written by a setup step the project runs first, such as a framework task that exports its '
                        .'routes or translations — or left out by the Dockerfile\'s COPY list. Commit the file, run the '
                        .'step that generates it before the build, or copy it into the image, then deploy again.';
                },
            ],
            // The app evaluates its own configuration while it builds (next-auth, t3-env, a `throw` in a config module),
            // so a value it insists on stops the build, not the start.
            'build-env-missing' => [
                '/Error: No ([A-Z][A-Z0-9_]{2,}) has been provided/',
                static fn (array $m): string => "The application needs {$m[1]} while it builds: it reads its configuration at "
                        .'build time and stopped because nothing set it, so the code never reached the point of failing. '
                        ."Set {$m[1]}, and the other values the repository's .env.example lists, under the application's "
                        .'environment variables and deploy again.',
            ],
        ];
    }

    /**
     * Embedded assets precede the marker rule, which a build missing its frontend never reaches; the marker counts only on a BuildKit
     * output line, as the echoed RUN holds the same words. A constrained dependency means cgo; the constrained package itself does not.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function goRules(): array
    {
        return [
            'missing-embedded-assets' => [
                '/pattern [^\s:]*:?\S*: no matching files found/i',
                static fn (): string => 'This project embeds files that have to be produced by an earlier build step, '
                        .'and that step is not part of the automatic recipe. It needs a PanelAlpha page to describe its build.',
            ],

            // cmd/go names the excluded package on a line of its own, with no `package ` or
            // `imports ` in front (`github.com/yalue/onnxruntime_go: build constraints exclude
            // all Go files in …`), and older chains prefix it with
            // `imports `. Both are a dependency, because the package being built says `package X:`
            // and the rule below keeps it.
            'go-cgo-required' => [
                '/^(?:[ \t]*imports[ \t]+)?([\w.\/@-]+): build constraints exclude all Go files/m',
                static fn (array $m): string => "The Go package `{$m[1]}` wraps C code, so it compiles only with cgo, "
                        .'and this build ran without a C compiler. The engine builds on its Debian Go image with cgo on '
                        .'when it recognises C code in the project or a known dependency; it did not here, so add a '
                        .'Dockerfile that builds on a Debian `golang` image with `CGO_ENABLED=1` and runs the binary '
                        .'on a Debian base.',
            ],

            'go-package-excluded' => [
                '/\bpackage ([\w.\/@-]+): build constraints exclude all Go files/',
                static fn (array $m): string => "The Go package `{$m[1]}` that this build compiles has no file the build includes: "
                        .'a build constraint (a `//go:build` line, such as a tag the build does not set) '
                        .'excludes every one of them. The program is most likely in another directory; '
                        .'set the build command to build that package. The full output is in the deploy log.',
            ],

            // cmd/go fetches a module the module proxy does not serve straight from its repository, with git, and the
            // alpine Go image has none (`unable to resolve git version`, or `missing Git command` on older Go).
            'go-module-needs-git' => [
                '/^(?:go: ([^\s@:]+)@[^\s:]+: |[^\n]*?)(?:unable to resolve git version: failed to execute git version|[^\n]*missing Git command)/m',
                static fn (array $m): string => 'The Go build had to fetch '.(($m[1] ?? '') !== '' ? "the module `{$m[1]}`" : 'a module')
                        .' straight from its git repository, because the Go module proxy does not serve it, and the build '
                        .'image has no git. A module the proxy does not serve is most often a private repository, which a deploy '
                        .'cannot fetch in any image: commit the dependencies with `go mod vendor` (the build then reads vendor/ '
                        .'and fetches nothing), or make the module public. The full output is in the deploy log.',
            ],

            'go-entrypoint-not-found' => [
                '/^#\d+\s+[\d.]+\s+PANELALPHA: no runnable Go program found/m',
                static fn (): string => 'No runnable program was found in this Go repository — the entrypoint could not be located automatically.',
            ],
        ];
    }

    /**
     * The app rejecting its own settings, almost always a secret left for the operator, and a datastore an earlier deploy created,
     * which keeps its first password: the env var is read only at first start.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function configurationRules(): array
    {
        return [
            'bind-source-missing' => [
                '#bind source path does not exist: /home/[^/\s]+/project/(\S+)#i',
                static fn (array $m): string => "The compose file binds `{$m[1]}`, which is not in the repository. The project expects "
                        .'it to exist before it starts, often copied from an example file next to it: commit it, or create it '
                        .'in a deploy hook.',
            ],

            'compose-required-variable' => [
                self::COMPOSE_REQUIRED_VARIABLE,
                static fn (array $m, string $output = ''): string => self::composeRequiredVariables($output !== '' ? $output : $m[0]),
            ],

            'compose-port-invalid' => [
                self::COMPOSE_PORT_INVALID,
                static fn (array $m): string => self::composePortAdvice($m),
            ],

            'env-validation-failed' => [
                '/(environment variables? (has|have) failed the following validations|should not be one of the following values|must be longer than or equal to \d+ characters)/i',
                static fn (): string => 'The application refused to start because one of its settings is missing or still has a placeholder value. '
                        .'Set it under the application\'s environment variables and deploy again.',
            ],

            'database-auth-failed' => [
                self::DATABASE_AUTH_FAILURE,
                static fn (): string => 'The application could not sign in to its database. '.self::DATABASE_KEEPS_OLD_PASSWORD,
            ],
        ];
    }

    /**
     * The out-of-sync lockfile precedes dependency-conflict, as its log carries `npm warn ERESOLVE` lines; that rule takes npm's error
     * form only, and ERESOLVE as a case-sensitive word (Vite's `--debug` dump prints `createResolver`). npm crashing on its own tree
     * comes before both, as it prints no reason the other two would read.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function projectSetupRules(): array
    {
        return [
            'missing-build-script' => [
                '/(Missing script: ["\']?build|npm ERR! missing script: build)/i',
                static fn (): string => 'The project has no "build" script in package.json, so there is nothing to compile.',
            ],

            'angular-project-ambiguous' => [
                '/(Cannot determine project(?: or target)? for command|This is a multi-project workspace)/i',
                static fn (): string => 'The Angular workspace has several projects and the build did not name one, so '
                        .'`ng build` refused to guess. Add a "build" script to package.json that names '
                        .'the project to deploy (`ng build <project>`).',
            ],

            'npm-lockfile-out-of-sync' => [
                '/can only install packages when your package\.json and package-lock\.json'
                    .'(?: or npm-shrinkwrap\.json)? are in sync/i',
                static function (array $m, string $output = ''): string {
                    $detail = preg_match('/npm (?:error|ERR!) ((?:Missing|Invalid): [^\n]+)/i', $output, $d) === 1
                        ? ' (npm: '.trim($d[1]).')'
                        : '';

                    return "The project's package-lock.json does not match its package.json{$detail}, "
                        .'and `npm ci` installs only from a lockfile that does. Regenerate it with '
                        .'`npm install` and commit it.';
                },
            ],

            'npm-dependency-tree-crash' => [
                '/npm (?:error|ERR!) Cannot read properties of null \(reading \'edgesOut\'\)/',
                static fn (): string => 'npm itself crashed while it built the dependency tree (`Cannot read properties of null '
                        .'(reading \'edgesOut\')`) — a bug inside npm\'s resolver, not a statement about this project\'s '
                        .'dependencies. Installing from a committed package-lock.json with `npm ci`, or running a newer '
                        .'npm in the Dockerfile (`RUN npm install -g npm@latest`) before the install step, usually avoids it.',
            ],

            // The error code only: pnpm 10 prints the same `Ignored build scripts:` list as a warning and carries on.
            'pnpm-build-scripts-not-approved' => [
                '/\bERR_PNPM_IGNORED_BUILDS\b/',
                static fn (array $m, string $output = ''): string => self::pnpmBuildScriptsNotApproved($output),
            ],

            'dependency-conflict' => [
                '/^(?:(?!npm warn)[^\n])*?((?-i:\bERESOLVE\b)|unable to resolve dependency tree|conflicting peer dependency)/im',
                static fn (array $m, string $output = ''): string => self::dependencyConflict($output),
            ],

            // A workspace whose root build compiles every package leaves one page per app; GenericServe refuses to
            // guess which one is served, so the failure has to say what the build did.
            'static-build-several-sites' => [
                '/Static build finished but (\S+)\/index\.html is missing; the build wrote index\.html in several directories: ([^\n]+)/',
                static fn (array $m): string => 'The build succeeded but wrote a page into several directories ('
                        .self::clip($m[2]).'), so there is no single site to serve: the repository builds several '
                        .'applications at once. Build only the one that is the site, or deploy the project with a '
                        .'strategy that runs its own server.',
            ],
        ];
    }

    /**
     * A peer conflict, named by the pair npm's own ERESOLVE block reports (`While resolving:` and `Found:`, the two lines that
     * survive {@see FailureOutput::select()}'s window): "the dependencies conflict" alone tells an operator nothing to change.
     */
    private static function dependencyConflict(string $output): string
    {
        $resolving = self::npmField($output, 'While resolving');
        $found = self::npmField($output, 'Found');

        $lead = "The project's dependencies conflict with each other and could not be installed";
        if ($resolving !== null && $found !== null) {
            $lead .= ": npm was resolving {$resolving} and found {$found} in the tree, which breaks a peer range "
                .'another dependency declares';
        } elseif ($resolving !== null) {
            $lead .= ": npm was resolving {$resolving} and no version of it satisfies the peer ranges around it";
        }

        return $lead.'. Align those versions in package.json, or install with `--legacy-peer-deps` (in the Dockerfile '
            .'that installs them), and commit the result: npm will not resolve them on its own.';
    }

    /**
     * The package npm named on its `npm error <label>: <package>` line, prefixed per BuildKit step when the build printed it.
     */
    private static function npmField(string $output, string $label): ?string
    {
        $pattern = '/^(?:#\d+ [\d.]+ )?npm (?:error|ERR!) '.preg_quote($label, '/').': ([^\s,;]+)/m';
        if (preg_match($pattern, $output, $m) !== 1) {
            return null;
        }

        return self::clip($m[1]);
    }

    /**
     * npm's `syscall spawn git` reads as a dependency problem; the host compile picks its image from what the project declares
     * (NodeRuntime::needsGitBinary()) and retries a missing program in an image that has it, so when both miss, this is the
     * only place to say what happened.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function gitBinaryRules(): array
    {
        return [
            // Before the binary: an image build has git installed and no `.git`, and its output may carry a host
            // compile's missing-binary line from a recipe tried earlier. A git command a build only prints is not it.
            'git-repository-missing' => [
                '/Command failed: git [^\n]*\n(?:[^\n]*\n)?[^\n]*fatal: not a git repository/i',
                static fn (): string => 'The build runs git on the repository (here to read its history), and it ran '
                        .'without one: a deploy clones only the newest commit and leaves .git out of an image build. '
                        .'If the build needs the history, set `git: {history: full}` in .panelalpha/panelalpha.yaml: '
                        .'the engine then fetches it and keeps .git in the build.',
            ],

            'git-binary-missing' => [
                '/(Executable not found in \$PATH:\s*["\']git["\']|syscall spawn git'
                    .'|git dep preparation failed|git: (command )?not found)/i',
                static fn (): string => 'This build needs the git binary and the image it ran in has none. '
                        .'The build image is chosen from what the project declares — a git call written '
                        .'as `git <subcommand>`, or a dependency that resolves to a git URL — so try '
                        .'again after an engine update, or name an image that carries git in a '
                        .'panelalpha.yaml.',
            ],
        ];
    }

    /**
     * A build script that calls a program the image does not carry: the shell says which, and the deploy stops on exit code 127. Git has its
     * own rule above; this one names everything else (superserve's monorepo `build` runs turbo over a Python package and calls `uv`).
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function missingCommandRules(): array
    {
        return [
            'build-command-missing' => [
                '/(?:^|\/)(?:ba|da|a)?sh: (?:line \d+: |\d+: )?([\w.+-]+): (?:command )?not found'
                    .'|command not found: ([\w.+-]+)'
                    .'|env: [\'"]([\w.+-]+)[\'"]: No such file or directory'
                    .'|Executable not found in \$PATH:\s*["\']([^"\']+)["\']/m',
                static function (array $m, string $output = '', string $context = ''): ?string {
                    if (self::isReleaseFailure($output) || self::isInstallScriptFailure($output)) {
                        return null;
                    }
                    $bin = '';
                    foreach ([1, 2, 3, 4] as $group) {
                        if (($m[$group] ?? '') !== '') {
                            $bin = $m[$group];
                            break;
                        }
                    }
                    $named = $bin === '' ? 'a program it needs' : "`{$bin}`";

                    $file = self::repositoryBuildFile($output, $context);
                    if ($file !== null) {
                        return self::repositoryBuildCommandMissing($file, $bin, $named, $output, $context);
                    }

                    return 'The build calls '.$named.' and the image it was built in does not have it, so the '
                        .'build stopped there (exit code 127). Either stop that step from running — a '
                        ."monorepo's single `build` runs every workspace member, including the ones this "
                        .'application does not need — or name an image that carries '.$named.' in a `panelalpha.yaml`.';
                },
            ],
        ];
    }

    /** The programs the official Node.js images used to carry, by the major that dropped them. */
    private const NODE_IMAGE_DROPPED = ['corepack' => 25, 'yarn' => 26];

    /**
     * A program missing in a step of the repository's own Dockerfile: the image is that file's FROM line, so neither a
     * panelalpha.yaml image nor the engine can supply it. corepack and Yarn get their own sentence: the official Node.js
     * images dropped them (corepack with Node 25, Yarn with Node 26), so a stage FROM a floating tag (`node:lts`,
     * `node:alpine`) that built for years fails once the tag moves (lrc-maker's `corepack enable`, terraboard's `yarn
     * install`, both FROM node:lts in December 2026). Compose prints only the failed step, never its stage's FROM line,
     * so without it the sentence says when it applies; a stage known to be FROM another image gets the general one.
     */
    private static function repositoryBuildCommandMissing(string $file, string $bin, string $named, string $output, string $context): string
    {
        $generic = "The project's {$file} runs {$named} in an image that does not have it, so the build stopped there "
            .'(exit code 127).';
        $dropped = self::NODE_IMAGE_DROPPED[$bin] ?? null;
        $image = self::failedStageImage($output."\n".$context);
        if ($dropped !== null) {
            $install = $bin === 'corepack' ? '`RUN npm install -g corepack` before `corepack enable`' : '`RUN npm install -g yarn` before the step that calls it';
            $fix = " Only a change to the {$file} fixes it: add {$install}, or build that stage FROM node:24.";
            if ($image === null) {
                return $generic.' If that stage is built FROM a Node.js image: the official ones no longer ship corepack since '
                    .'Node 25 nor Yarn since Node 26, and the floating tags (node:lts, node:latest, node:alpine) now point '
                    .'at such a release.'.$fix;
            }
            if (preg_match('#^(?:docker\.io/)?(?:library/)?node(?::([\w.-]+))?$#', $image, $tag) === 1) {
                $version = $tag[1] ?? 'latest';
                $major = preg_match('/^(\d+)/', $version, $d) === 1 ? (int) $d[1] : null;
                if ($major === null || $major >= $dropped) {
                    return "The project's {$file} runs {$named} in a stage built FROM node:{$version}, and that image does not "
                        ."have it, so the build stopped there (exit code 127). The official Node.js images no longer ship {$bin} "
                        ."since Node {$dropped}".($major === null ? ", and the `{$version}` tag now points at such a release" : '')
                        .'.'.$fix;
                }
            }
        }

        return $generic." That image is the one the {$file}'s FROM line names, not one the engine chooses: install "
            ."{$named} in the {$file} before the step that calls it, or build that stage FROM an image that carries it.";
    }

    /**
     * The image the failed BuildKit step's stage starts FROM, when the output still has that stage's `[<stage> 1/6] FROM
     * <ref>@<digest>` line. The stage is read from the failed step: its `> [<stage> 4/6] RUN …:` header, else the
     * `#11 [<stage> 4/6] RUN` line of the step whose `#11 ERROR:` follows. An unnamed single stage prints no name and
     * pads the step number (`[ 1/12]`).
     */
    private static function failedStageImage(string $text): ?string
    {
        $step = '\[\s*(?:([\w.-]+) )?\d+\/\d+\] RUN ';
        if (preg_match('/^\s*> '.$step.'/m', $text, $failed) !== 1
            && (preg_match('/^#(\d+) ERROR: /m', $text, $error) !== 1
                || preg_match('/^#'.$error[1].' '.$step.'/m', $text, $failed) !== 1)) {
            return null;
        }
        $stage = ($failed[1] ?? '') === '' ? '' : preg_quote($failed[1], '/').' ';
        if (preg_match('/^(?:#\d+ )?\[\s*'.$stage.'1\/\d+\] FROM (?:--platform=\S+ )?([^\s@]+)/m', $text, $from) !== 1) {
            return null;
        }

        return $from[1];
    }

    /**
     * BuildKit often omits bun's own note and shows only the RUN and its exit code. The Poetry rule is telemetry (the engine installs
     * those with `poetry install --no-root`); the shell's own error line is preferred to BuildKit's generic exit code.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function installRules(): array
    {
        return [
            // Ahead of prepare-script-failed: a script that fails on a tool the image lacks (npm in the bun image, go) is
            // not the hook installer that sentence explains.
            'install-script-tool-missing' => [
                '/\berror: ((?:pre|post)?(?:install|prepare)) script from "([^"]+)" exited with \d+/',
                static fn (array $m, string $output = ''): ?string => self::missingToolInInstallScript($m[1], $output),
            ],

            'prepare-script-failed' => [
                '/prepare script from .+ exited with \d+/i',
                static fn (): string => 'A package.json "prepare" script failed during install. '
                        .'A build has no git repository and may have no git binary, so a script wiring or '
                        .'checking git hooks (husky, lefthook, `git config core.hooksPath`) cannot run there.',
            ],

            'git-exec-failed' => [
                '/Error: exec: ["\']git["\']/i',
                static fn (): string => 'A build step needed the git binary (often lefthook/husky install). '
                        .'Those hooks are skipped in hosting builds — try deploying again after an engine update.',
            ],

            'bun-lockfile-outdated' => [
                '/error parsing lockfile:\s*Outdated lockfile version/i',
                static fn (): string => 'The Bun lockfile was written by a newer Bun than the one used to install dependencies. '
                        .'The hosting image should use a current Bun — try deploying again after an engine update.',
            ],

            'bun-lockfile-frozen' => [
                '/lockfile had changes, but lockfile is frozen/i',
                static fn (): string => 'Dependency install refused to change the lockfile (frozen install). '
                        .'The lockfile may not match package.json, or was produced by a different Bun version.',
            ],

            'bun-frozen-install-failed' => [
                '/RUN bun install --frozen-lockfile[\s\S]{0,400}?did not complete successfully: exit code: 1/i',
                static fn (): string => 'Bun could not install dependencies with a frozen lockfile (usually a Bun version mismatch). '
                        .'Try deploying again after an engine update that installs without --frozen-lockfile.',
            ],

            'missing-package-at-runtime' => [
                '/error: Cannot find package ["\']([^"\']+)["\']/i',
                static fn (array $m): string => "A required package ({$m[1]}) was missing when the app started. The install step may have been incomplete.",
            ],

            // Ahead of dependency-not-found: `aim==` is no missing package but a version an unset build argument emptied
            // (aimhubio/aim's docker/Dockerfile runs `pip install aim==$AIM_VERSION`, which only its release script fills in).
            'dependency-version-arg-unset' => [
                '/could not find a version that satisfies the requirement ([A-Za-z0-9][A-Za-z0-9._-]*(?:\[[^\]\s]*\])?)(===|==|~=|>=|<=|!=)(?=\s|$)/i',
                static fn (array $m, string $output = '', string $context = ''): ?string => self::emptiedVersionPin(
                    $m[1],
                    $m[2],
                    $output."\n".$context
                ),
            ],

            // Ahead of dependency-not-found: `torch==2.5.1+cu121` (DerpZhenjun/LabourLawyer, a `pip freeze` of a CUDA machine)
            // exists, but only on PyTorch's own index; PyPI lists 2.5.1 without the label.
            'dependency-local-version' => [
                '/could not find a version that satisfies the requirement ([A-Za-z0-9][A-Za-z0-9._-]*)(?:\[[^\]\s]*\])?===?'
                    .'([0-9][A-Za-z0-9.!]*)\+([A-Za-z0-9.]+) \(from versions: ([^)\n]*)\)/i',
                static fn (array $m): ?string => self::localVersionPin($m[1], $m[2], $m[3], $m[4]),
            ],

            // Ahead of dependency-not-found: pywin32 (waseens/deep-search-pro) and windows-curses publish Windows wheels only,
            // so pip on Linux sees no version at all, as if the package did not exist.
            'dependency-windows-only' => [
                '/could not find a version that satisfies the requirement ((pywin32|windows-curses)(?![A-Za-z0-9._-])[^\s(]*) '
                    .'\(from versions: none\)/i',
                static fn (array $m): string => "The project requires {$m[2]}, which is published for Windows only: PyPI has no "
                        .'build of it for Linux, where the app is built and runs, so pip finds no version at all. If the '
                        .'app needs it only on Windows, mark the line in requirements.txt '
                        ."(`{$m[1]}; sys_platform == \"win32\"`) so a Linux install skips it. Code that needs Windows itself "
                        .'(COM, Microsoft Office) cannot run on a Linux server.',
            ],

            'dependency-not-found' => [
                '/could not find a version that satisfies the requirement/i',
                static fn (): string => 'One of the project\'s dependencies could not be found in the package registry.',
            ],

            'python-non-package-poetry' => [
                '/Building a package is not possible in non-package mode/i',
                static fn (): string => 'This project is a Poetry application, not a Python package, so its own code '
                        .'cannot be installed as a library. It needs to be run from its source '
                        .'with its dependencies installed — name a runnable entry point, or use a '
                        .'recipe that installs with `poetry install --no-root`.',
            ],

            // pip reports a backend whose import raises ImportError as BackendUnavailable; the same too-old setuptools
            // raising AttributeError on Python 3.12 (`pkgutil.ImpImporter`, gone since 3.12) is a plain hook failure
            // whose traceback ends in that line instead (Shapely 1.8.5 pins setuptools<64).
            'python-build-backend-unavailable' => [
                '/BackendUnavailable: Cannot import [\'"]([^\'"\n]+)[\'"]'
                    .'|AttributeError: module \'pkgutil\' has no attribute \'ImpImporter\'/',
                static function (array $m, string $output = ''): string {
                    $package = self::sourceBuiltPackage($output, $m[0]);
                    $backend = ($m[1] ?? '') !== ''
                        ? "could not import the build backend (`{$m[1]}`) it declares on this Python"
                        : 'the setuptools its build pins cannot run on this Python (it needs `pkgutil.ImpImporter`, '
                            .'which Python 3.12 removed)';

                    return 'The project\'s pinned Python dependencies could not be built: pip had to build '
                        .($package ?? 'one')." from source and {$backend}. "
                        .'A package released before this Python version usually pins a build tool too old for it (numpy '
                        .'1.22 to 1.24 pins setuptools 59.2, which cannot run on Python 3.12). Upgrade that pin to a release '
                        .'with wheels for this Python, or name an older Python in `.python-version`.';
                },
            ],

            // An old sdist with no [build-system] gets the newest setuptools in pip's isolated build, and its setup.py
            // still imports a helper setuptools has since dropped (django-allauth 0.44: `convert_path`).
            'python-sdist-setuptools-api-removed' => [
                '/ImportError: cannot import name [\'"](\w+)[\'"] from [\'"](setuptools[\w.]*)[\'"]/',
                static function (array $m, string $output = ''): string {
                    $package = self::sourceBuiltPackage($output, $m[0]);

                    return 'A Python dependency could not be built: pip had to build '.($package ?? 'one').' from source, '
                        ."and its setup.py imports `{$m[1]}` from `{$m[2]}`, which current setuptools no longer provides. "
                        .'A source package that does not pin its build tools is built with the newest setuptools, so a '
                        .'release written for an older one stops here. Upgrade that package to a newer release (one that '
                        .'ships a wheel needs no build at all), or deploy with a Dockerfile that installs the project with '
                        .'the tools it was written for.';
                },
            ],

            // poetry-core builds the project itself when pip installs it, and refuses a `readme` the repository lacks.
            'python-poetry-readme-missing' => [
                '/Readme path `([^`\n]+)` does not exist/',
                static function (array $m): string {
                    $path = preg_replace('#^/app/#', '', $m[1]) ?? $m[1];

                    return "The project's pyproject.toml names a readme (`{$path}`) that is not in the repository, so "
                        .'Poetry refuses to build the project when pip installs it. Commit that file or remove the '
                        .'`readme` line; if the project is an application rather than a library, set '
                        .'`package-mode = false` under `[tool.poetry]` and only its dependencies are installed.';
                },
            ],

            'python-dependency-resolution-exhausted' => [
                '/\bResolutionTooDeep\b/',
                static fn (): string => 'pip gave up resolving the project\'s Python dependencies: the versions it asks for '
                        .'cannot all be installed together, or so many of them are open-ended (`>=` with no upper bound) '
                        .'that the resolver kept backtracking. Pin the versions that must agree (a lock file, or `pip freeze` '
                        .'of an environment that works) and drop the ones the app does not need.',
            ],

            'dockerfile-no-from' => [
                '/no build stage|the Dockerfile cannot be empty|file with no instructions'
                    .'|dockerfile contains no stages to build/i',
                static fn (): string => 'The Dockerfile has no FROM line, so there is nothing to build. '
                        .'Start it with `FROM <base image>`, or remove it so the engine detects the project itself.',
            ],

            // Yarn 1 reads `workspace:*` as a version to fetch from the registry, so a package linked from
            // the same repository is unresolvable: the protocol belongs to Bun, pnpm and Yarn Berry.
            'yarn-1-workspace-protocol' => [
                '/error Couldn\'t find any versions for "([^"\n]+)" that matches "workspace:/i',
                static fn (array $m): string => 'A build step installs with Yarn 1, which treats `workspace:` as a version '
                        ."to fetch from the npm registry, so `{$m[1]}` cannot be resolved — that range is the protocol "
                        .'Bun, pnpm and Yarn Berry use to link a package from the same repository. Install with the '
                        .'package manager the project pins (its `packageManager` field and lockfile, e.g. `bun install` '
                        .'with its bun.lockb), or with the Dockerfile the repository ships for that.',
            ],

            'install-error-line' => [
                '/^#\d+\s+\d+\.\d+\s+(error:[^\n]+)/im',
                static fn (array $m): string => 'Install or build failed: '.trim($m[1]),
            ],
        ];
    }

    /**
     * pip asked for `<package><operator>` with no version, and the failing step writes that version as a build variable
     * (`pip install aim==$AIM_VERSION`, `RUN pip install "aim==${AIM_VERSION}"`): the argument had no value, so the package
     * is in the registry and only the build argument is missing. Null when no variable stands there, so a pin the project
     * itself left empty stays dependency-not-found.
     */
    private static function emptiedVersionPin(string $package, string $operator, string $text): ?string
    {
        $pattern = '/(?<![A-Za-z0-9._-])'.preg_quote($package, '/').preg_quote($operator, '/')
            .'\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?/i';
        if (preg_match_all($pattern, $text, $m) === 0) {
            return null;
        }

        $name = $m[1][0];

        return "The project's Dockerfile installs {$package} at the version held in the build argument {$name} "
            ."(`{$package}{$operator}\${$name}`), which has no default: it only builds when the project's own tooling "
            ."passes --build-arg {$name}=..., and nothing in the repository supplies it, so pip was asked for an empty "
            ."version. The package itself is in the registry. Set {$name} under `build_args` in a panelalpha.yaml, or "
            .'give the argument a default in the Dockerfile.';
    }

    /**
     * pip was asked for `<package>==<version>+<label>` and PyPI lists that version without the label: the pinned build is a
     * local one (PyTorch's CUDA and CPU builds, `+cu121`, `+cpu`), published only on its vendor's own index. Null when
     * PyPI does not have the version either, which stays dependency-not-found.
     */
    private static function localVersionPin(string $package, string $version, string $label, string $versions): ?string
    {
        if (! in_array($version, array_map('trim', explode(',', $versions)), true)) {
            return null;
        }

        $torch = in_array(strtolower($package), ['torch', 'torchvision', 'torchaudio'], true)
            && preg_match('/^(?:cu\d+|cpu|rocm[\d.]+)$/i', $label) === 1;
        $index = $torch
            ? "add `--extra-index-url https://download.pytorch.org/whl/{$label}` as the first line of requirements.txt"
            : 'name the index that build comes from in requirements.txt (`--extra-index-url <index URL>`)';

        return "The project pins {$package}=={$version}+{$label}. The `+{$label}` part is a local version label: builds "
            ."that carry one are published only on their vendor's own package index, not on PyPI, which pip reads and "
            ."which has {$package} {$version} without the label. Pin `{$package}=={$version}`, or {$index}. Such a pin "
            .'usually comes from `pip freeze` on a machine with a GPU.';
    }

    /**
     * pnpm refusing to install because dependencies want to run build scripts the project never approved. pnpm 10 only
     * warns; 11 and newer fail (`strictDepBuilds`) and read the approval only from pnpm-workspace.yaml, no longer from
     * package.json `pnpm`. Seen almost only in a repository's own Dockerfile that installs the latest pnpm unpinned
     * (`npm install -g pnpm`, `corepack enable pnpm` without `packageManager`, `corepack prepare pnpm@latest`): the
     * engine's own install pins pnpm and allows the builds itself when the project has no policy.
     */
    private static function pnpmBuildScriptsNotApproved(string $output): string
    {
        $packages = [];
        if (preg_match('/Ignored build scripts: ([^\n]+)/', $output, $m) === 1) {
            foreach (preg_split('/\s*,\s*/', rtrim(trim($m[1]), '.')) ?: [] as $entry) {
                $name = preg_replace('/(?<=.)@.*$/', '', trim($entry));
                if (is_string($name) && $name !== '' && ! in_array($name, $packages, true)) {
                    $packages[] = $name;
                }
            }
        }

        $shown = array_slice($packages, 0, 4);
        $more = count($packages) - count($shown);
        $which = $shown === []
            ? 'dependencies want to run build scripts'
            : 'dependencies want to run build scripts ('.implode(', ', $shown).($more > 0 ? " and {$more} more" : '').')';
        $allow = $shown === [] ? '<package>: true' : implode(', ', array_map(static fn (string $n): string => "{$n}: true", $shown));

        return "pnpm stopped the install because {$which} that the project has not approved (ERR_PNPM_IGNORED_BUILDS). "
            .'pnpm 11 and newer fail the install on this, where pnpm 10 only warned, and they read the approval only '
            .'from pnpm-workspace.yaml, not from package.json\'s `pnpm` field. A Dockerfile that installs pnpm without a '
            .'version (`npm install -g pnpm`, `corepack enable pnpm` with no `packageManager` in package.json) now gets '
            .'such a pnpm. Pin the pnpm the project was made with (`packageManager` in package.json, or `pnpm@10` in the '
            ."Dockerfile), or approve the builds in pnpm-workspace.yaml (`allowBuilds: { {$allow} }`) and copy that file "
            .'into the image before the install.';
    }

    /**
     * What a package.json install hook failed on, when the log shows it needed a tool the build image does not have: a
     * second package manager (`/bin/sh: 1: npm: not found` in the bun image) or another language's toolchain (a
     * spawned command with no such executable, which the script's own error reports as `exited null`). Null when the
     * output shows neither, leaving the hook to prepare-script-failed.
     */
    private static function missingToolInInstallScript(string $script, string $output): ?string
    {
        if (preg_match('#(?:/bin/sh: \d+|/bin/bash: line \d+): ([\w.+-]+): (?:command )?not found#', $output, $m) === 1) {
            $runs = "the {$m[1]} command";
        } elseif (preg_match('/\berror: ([^\n]+?) exited null\b/', $output, $m) === 1) {
            $runs = '`'.self::clip(trim($m[1])).'`';
        } else {
            return null;
        }

        return "The project's own \"{$script}\" script failed during install: it runs {$runs}, which this build image does not "
            .'provide. PanelAlpha builds the project with Node and the package manager its lockfile names, in a stock image '
            .'without another language\'s toolchain, so this step belongs in the repository\'s own Dockerfile (or an image '
            .'named in panelalpha.yaml) that carries it.';
    }

    /**
     * The source package pip was building when $failure was printed: the last sdist it downloaded before that line
     * (`Downloading Shapely-1.8.5.post1.tar.gz (200 kB)`), as "`Shapely` 1.8.5.post1". Null when the output does not
     * show one, as for a cached download or the project's own tree.
     */
    private static function sourceBuiltPackage(string $output, string $failure): ?string
    {
        $at = strpos($output, $failure);
        $before = $at === false ? $output : substr($output, 0, $at);
        if (preg_match_all('/\bDownloading ([A-Za-z0-9][A-Za-z0-9._]*(?:-[A-Za-z][A-Za-z0-9._]*)*)-(\d[\w.!+]*)\.(?:tar\.gz|zip)\b/', $before, $m) < 1) {
            return null;
        }
        $last = count($m[1]) - 1;

        return "`{$m[1][$last]}` {$m[2][$last]}";
    }

    /**
     * A remote that listed its refs is readable, since a private or missing repository is refused before that line, so a stop after
     * it is the git host dropping requests.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function repositoryRules(): array
    {
        return [
            'repo-connection-cut' => [
                '/fatal: unable to access \'[^\']*\': (?:(?:Send|Recv) failure: )?(?:Connection reset by peer|Empty reply from server)'
                    .'|kex_exchange_identification: read: Connection reset by peer'
                    .'|HTTP\/2 stream \d+ was not closed cleanly/i',
                static fn (): string => 'The connection to the git host was cut before it answered (a reset, not a refusal). '
                        .'That is the network between this server and the git host, not the repository: it was never read. '
                        .'Deploy again, and if it keeps happening check the path to the git host (firewall, proxy, MTU).',
            ],

            'repo-read-interrupted' => [
                '/expected flush after ref listing/i',
                static fn (): string => 'The repository started answering and then stopped partway through the clone. '
                        .'A private or missing repository is refused before that point, so this is the '
                        .'git host limiting or dropping requests, not the repository. Deploy again in a few minutes.',
            ],

            'repo-auth-failed' => [
                '/(fatal: could not read Username|Authentication failed|remote: Invalid username or password)/i',
                static fn (): string => 'The repository could not be read. Check that it is public, or that the access token is valid.',
            ],

            'repo-not-found' => [
                '/(fatal: repository .* not found|ERROR: Repository not found)/i',
                static fn (): string => 'The repository was not found. Check the address and whether it is private.',
            ],

            // A tag can point at a tree or a blob instead of a commit (github.com/git-fixtures/tags has both): the create-time
            // ls-remote lists it like any tag and cannot tell, and `git clone --branch` then has nothing to check out
            // (git 2.43-2.47 crash right after saying so).
            'repo-ref-not-commit' => [
                '/^error: object [0-9a-f]{7,64} is a (tree|blob), not a commit$/m',
                static fn (array $m): string => "The branch or tag the project deploys points at a git {$m[1]}, not at a commit, "
                        .'so there is no version of the code to check out. Such a tag only marks a folder or a single file '
                        .'in the repository. Deploy a branch, or a tag that points at a commit, instead.',
            ],
        ];
    }

    /**
     * A Procfile `release:` line that exited non-zero. The engine's own sentence for it (AppLauncher::runReleaseProcess())
     * only says the release failed; the cause is whatever the app printed under it, so it is quoted, and the app-side
     * causes worth a way out get their own rule (a missing master key, a database host that resolves to nothing, a database
     * address that does not parse, no database address at all, an image that carries the lockfile but not the gems). Last, because a release also starts
     * its dependencies and fails for the same reasons a build does: those rules name those better.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function releaseRules(): array
    {
        return [
            'release-missing-rails-master-key' => [
                // The app's own wording (`## ERROR: You are running in production but RAILS_MASTER_KEY is not set!`) and
                // Rails' own `ActiveSupport::EncryptedFile::MissingKeyError`, which it raises as
                // "Missing encryption key to decrypt file with. Ask the team for your master key ...".
                '/(?:RAILS_MASTER_KEY (?:is not set|has not been set|is missing)'
                    .'|Missing encryption key to decrypt file with)/i',
                static fn (): string => 'The app runs in production without RAILS_MASTER_KEY, the key Rails decrypts its '
                        ."credentials with: nothing in the project's environment provides it, so Rails refuses to start. "
                        .'Set RAILS_MASTER_KEY under the application\'s environment variables to the value in '
                        .'`config/master.key` — the file Rails writes beside `config/credentials.yml.enc`, and one git '
                        .'ignores, so a fresh clone never carries it — or, with no such file, run `bin/rails '
                        .'credentials:edit` in a copy of the project and use the `config/master.key` it writes, then '
                        .'deploy again.',
            ],

            'release-database-host-unresolved' => [
                '/could not translate host name "([^"\n]+)" to address/i',
                static fn (array $m): string => 'The app could not reach its database: it asks for host '
                        ."`{$m[1]}`, and no service in this project answers to that name. Give the application database "
                        .'settings that name a database it has — `DB_HOST` / `DATABASE_URL` in its environment variables, or a '
                        .'service with that name in its compose file — and deploy again.',
            ],

            'release-database-url-invalid' => [
                '/(?:Invalid database URL|invalid connection url)[^\n]*'
                    .'|\brelative URL without a base\b|\bRelativeUrlWithoutBase\b/i',
                static fn (): string => 'The app could not read a database address: the release task parsed the value it was '
                        ."given and found it blank or not a full URL, which Rust's `url` crate reports as "
                        .'`RelativeUrlWithoutBase`. The project gives this application no database it can use. Set '
                        ."`DATABASE_URL` under the application's environment variables to a full address — a Postgres "
                        .'one written as `postgres://user:password@localhost/dbname` makes the engine start a Postgres '
                        .'beside the app — and deploy again.',
            ],

            'release-database-not-configured' => [
                // libpq (Rails' pg, psycopg, node-postgres via libpq) and the MySQL client, given no host, try the
                // server's Unix socket inside the app's own container, where no database runs.
                '/connection to server on socket "[^"\n]*\.s\.PGSQL\.\d+" failed: No such file or directory'
                    ."|Can't connect to local (?:MySQL|MariaDB) server through socket/i",
                static fn (array $m): string => 'The app was given no database address: with no `DATABASE_URL` (or no host in '
                        .'its database settings), its database client looked for a '
                        .(stripos($m[0], 'PGSQL') !== false ? 'Postgres' : 'MySQL')
                        ." server on a socket inside the app's own container, where none runs. Set `DATABASE_URL` under the "
                        ."application's environment variables — to a database you already run, or to "
                        .(stripos($m[0], 'PGSQL') !== false
                            ? '`postgres://user:password@localhost/dbname`, which makes the engine start a Postgres'
                            : '`mysql://user:password@localhost/dbname`, which makes the engine start a MySQL')
                        .' beside the app — and deploy again.',
            ],

            'release-bundler-missing-gems' => [
                '/Could not find [^\n]* in locally installed gems|Bundler::GemNotFound'
                    .'|Bundler::Definition#materialize[^\n]*Could not find/',
                static fn (): string => "The app's image does not contain the gems its lockfile requires: Bundler found the "
                        ."application's `Gemfile.lock` but not the gems it names, because the image was built from a "
                        .'Dockerfile that never installs the bundle (typically one that sets `BUNDLE_PATH` and stops '
                        .'there). Add `bundle install` to the Dockerfile — or point `BUNDLE_PATH` at a bundle the image '
                        .'really contains — and deploy again.',
            ],

            'release-command-failed' => [
                '/^The Procfile release process exited with code (\d+)/m',
                static function (array $m, string $output = ''): string {
                    $said = self::releaseAppLine($output);

                    return "The project's release task exited with code {$m[1]}, so the new version was never started."
                        .($said === null
                            ? ' It printed nothing about why; the full output is in the deploy log.'
                            : ' The application said: '.self::sentence(self::clip($said)))
                        .' The release task is the project\'s own command (the Procfile `release:` line): fix what it '
                        .'reports and deploy again.';
                },
            ],
        ];
    }

    /** A package.json install hook that failed, which install-script-tool-missing names with the hook it ran in. */
    private static function isInstallScriptFailure(string $output): bool
    {
        return preg_match('/\berror: (?:pre|post)?(?:install|prepare) script from "[^"]+" exited with \d+/', $output) === 1;
    }

    /** A Procfile release's own failure, which the release rules quote: a program it lacks is the release's, not the build's. */
    private static function isReleaseFailure(string $output): bool
    {
        return preg_match('/^The Procfile release process exited with code \d+/m', $output) === 1;
    }

    /**
     * What the app itself printed in a failed release: the first line that reads like a diagnosis, after the engine's own
     * sentence and past compose's container reporting. A bare announcement (`bin/rails aborted!`, Python's
     * `Traceback (most recent call last):`, Bundler's `bundler: failed to load command: …`, Rust's
     * `thread 'main' (1) panicked at src/db.rs:47:58:`) is not one; the line under it is, and a `WARN` line is not a
     * failure at all (Rust's tracing prints one for every setting it fell back on). Null when the app printed nothing.
     */
    private static function releaseAppLine(string $output): ?string
    {
        $after = preg_replace('/^.*?The Procfile release process exited with code \d+[^\n]*\R/s', '', $output, 1) ?? $output;
        $first = null;
        $candidates = 0;
        foreach (preg_split('/\R/', $after) ?: [] as $line) {
            $line = trim($line);
            if ($line === ''
                || preg_match('/^(?:Network|Container|Volume|Image) \S+ (?:Creating|Created|Starting|Started|Waiting'
                    .'|Recreating|Recreated|Stopping|Stopped|Removing|Removed|Running|Healthy)$/', $line) === 1
                || preg_match('/^[\w.\/-]+ aborted!$|^Traceback \(most recent call last\):$'
                    .'|^bundler: (?:failed to load command|command not found):'
                    ."|^thread '[^']*'(?: \\(\\d+\\))? panicked at [^\n]*:$"
                    .'|^(?:TRACE|DEBUG|INFO|WARN)\s+[\w:]+:'
                    .'|^note: run with `RUST_BACKTRACE/', $line) === 1) {
                continue;
            }
            if (preg_match(self::APP_DIAGNOSIS, $line) === 1) {
                return $line;
            }
            $first ??= $line;
            if (++$candidates >= 40) {
                break;
            }
        }

        return $first;
    }

    /**
     * A COPY of a path the checkout lacks expects CI to have built it first, unless the COPY took it from another build stage,
     * where a relative source is resolved from that stage's root and the checkout's own copy of the file does not help.
     * build-step-failed is the last resort, still better than the dump.
     *
     * @return array<string, array{0: string, 1: callable(array<int|string, string>, string, string): ?string}>
     */
    private static function lastResortRules(): array
    {
        return [
            'build-context-missing' => [
                '/failed to (?:compute cache key|calculate checksum of ref)[^\n]*?"\/?([^"\n]+)": not found/i',
                static fn (array $m, string $output = ''): string => self::missingBuildPath($m[1], $output),
            ],

            'ruby-gem-not-loaded' => [
                '/LoadError: cannot load such file -- (\S+)/',
                static fn (array $m): string => "A Ruby build step requires `{$m[1]}`, which is not in the installed bundle "
                        ."(often a gem in a group the Dockerfile's BUNDLE_WITHOUT leaves out). The project's "
                        .'Dockerfile has to install it or stop requiring it.',
            ],

            'build-step-failed' => [
                '/did not complete successfully: exit code: (\d+)/i',
                static fn (array $m): string => "A build step failed (exit code {$m[1]}). The full output is in the deploy log.",
            ],
        ];
    }

    /**
     * The figure an image build that ran out of memory was held to, after its sentence: the deploy log's `Image build
     * memory` line is long gone from the tail a report or a client keeps, and without it "whichever is lower" leaves the
     * reader to guess which limit to raise. A host build's sentence, or no figure, is returned as it is.
     */
    public static function withImageBuildMemory(string $sentence, ?int $megabytes): string
    {
        if ($megabytes === null || $megabytes <= 0 || ! str_contains($sentence, self::IMAGE_BUILD_MEMORY_CHOICE)) {
            return $sentence;
        }

        return rtrim($sentence).' This build had '.$megabytes.' MB.';
    }

    /** A failed image build never got as far as starting a container. */
    public static function imageBuildFailed(string $output): bool
    {
        return preg_match('/^failed to solve:|did not complete successfully: exit code/im', $output) === 1;
    }

    /**
     * A path the build could not find: the checkout lacks it (CI or the operator produces it), the failing `COPY --from=`
     * looked for it in another build stage, which resolves sources from that stage's root, or in an image the Dockerfile only
     * pulls, or a build variable in the source expanded to nothing.
     */
    private static function missingBuildPath(string $path, string $output): string
    {
        $stageCopy = self::copyFromStage($output, $path);

        if ($stageCopy !== null) {
            [$stage, $source] = $stageCopy;

            // `--from=` names either a stage the Dockerfile builds or an image it pulls. A stage nothing but its `FROM` makes
            // up (BuildKit prints it as `[engine 1/1] FROM …`) has no step that could produce the file, so "that stage has to
            // produce it" sends the reader to a Dockerfile that cannot: only another tag of the image has the file.
            $image = self::imageBehindStage($output, $stage);

            if ($image !== null) {
                return "The project's Dockerfile copies `{$path}` from the stage `{$stage}`, which is only `FROM {$image}`: "
                    .'no step of the Dockerfile builds that stage, so the file has to come from that image itself, and '
                    .'the image the build pulled does not have it. Another tag of that image that carries the file, or a '
                    .'Dockerfile that builds the file itself, is what fixes it.';
            }

            $resolved = "The project's Dockerfile copies `{$path}` from its own build stage `{$stage}`, which does not "
                .'have that path: a source in `COPY --from=` is resolved from the root of that stage, not from '
                ."the repository or the stage's working directory. ";

            // A source the Dockerfile already writes out in full inside that stage is not a path to be corrected there: the
            // stage simply did not produce the file, which build arguments, the target architecture, or a step that did not run
            // decide. Saying "name the full path" would send that reader to a line that already has it.
            return str_starts_with($source, '/') === false
                ? $resolved."The Dockerfile has to name the file's full path inside that stage; only a change to the "
                    ."project's Dockerfile fixes it."
                : $resolved.'That stage has to produce the file, and the Dockerfile already names it in full there, so '
                    .'what leaves it out is on its side of the copy (a build argument or target architecture that names it '
                    .'differently, a build setting that decides whether it is written at all, or a step that did not run); '
                    ."only a change to the project's Dockerfile fixes it.";
        }

        // A source that climbs out of the build context (`COPY ../vendor /vendor`) can never be satisfied from the checkout: the
        // context is the repository root, so the file is neither in the repository nor something a step before the build can put
        // there, which is exactly what the CI sentence would ask for.
        $escaping = self::escapingContextSource($output, $path);

        if ($escaping !== null) {
            return "The repository's Dockerfile copies `{$path}` from `{$escaping}`, which is outside the build context: the "
                .'build runs on the checked-out repository, so that path is not in it, and no step before the build can put '
                .'it there. The Dockerfile has to copy the file from a path inside the repository, or the build has to use '
                .'the directory above the repository as its context.';
        }

        // A path a build variable emptied: an unset argument expands to nothing, so `COPY apps/${APP}/server` asks for
        // `apps/server`. "Produce it before the build" is the one advice that cannot help — the file is in the repository as
        // soon as the argument has its value — and the deployment can pass that value, so name the argument instead.
        $emptyArgument = self::emptyBuildArgSource($output, $path);

        if ($emptyArgument !== null) {
            [$source, $names] = $emptyArgument;
            $arguments = count($names) === 1
                ? "the build argument {$names[0]}"
                : 'the build arguments '.implode(' and ', $names);
            $passed = implode(' ', array_map(static fn (string $name): string => "--build-arg {$name}=...", $names));

            return "The repository's Dockerfile copies `{$path}` from `{$source}`, so the path depends on {$arguments}, "
                .'which the build did not set: an unset argument expands to nothing, and the copy then asks for a path '
                .'the repository does not have. The project only builds with it passed — its own tooling runs '
                ."`docker build {$passed}`, and this deployment passes the `build_args` a panelalpha.yaml declares — "
                .'or the Dockerfile has to give it a default.';
        }

        // A key or a certificate is generated, never committed: "produce it in CI" would tell the reader to put a secret in the
        // repository, when what the build needs is the file in place before it starts. An environment file (`.env.local`) is
        // the developer's own settings and secrets, which no CI step produces either, and committing it is the same mistake.
        $sentence = "The repository's Dockerfile copies `{$path}`, which is not in the repository. ";

        if (self::isKeyOrCertificate($path)) {
            return $sentence.'It is a key or a certificate, which a project generates and does not commit: the build '
                .'needs it created before the image is built (a script the project ships, or a step of its CI), and it '
                .'has to stay out of the repository.';
        }

        if (self::isEnvironmentFile($path)) {
            return self::missingEnvironmentFile($path);
        }

        return $sentence.'It is produced by a step that has to run before the image is built (usually CI), so the '
            .'image cannot be built from a clean checkout. If the repository does have it, .dockerignore excludes it.';
    }

    /** Only a `.local` file is never committed: another, such as the `.env.production` of a frontend build, may be and be ignored. */
    private static function missingEnvironmentFile(string $path): string
    {
        $holds = 'It is an environment file, which holds the settings, and often the secrets, of one machine, so ';
        $without = 'the Dockerfile has to build without it, and the app takes those values as its environment variables (as '
            .'build arguments where the build itself reads them).';
        if (str_ends_with(strtolower($path), '.local')) {
            return "The repository's Dockerfile copies `{$path}`, which is not in the repository. {$holds}the project keeps it "
                ."out of the repository and a clean checkout never has it. It has to stay out of the repository: {$without}";
        }

        return "The repository's Dockerfile copies `{$path}`, which the build did not find. If the repository does have it, "
            .".dockerignore excludes it, and the build finds it once .dockerignore lets it through. {$holds}a project usually "
            ."keeps it out of the repository. When it does, {$without}";
    }

    /**
     * A dotenv file a project keeps out of git (`.env`, `.env.local`, `config/.env.production`), not one of the templates
     * a repository does commit (`.env.example`, `.env.sample`).
     */
    private static function isEnvironmentFile(string $path): bool
    {
        $name = strtolower(basename($path));

        return preg_match('/^\.env(?:\.[a-z0-9_-]+)*$/', $name) === 1
            && preg_match('/\.(?:example|sample|template|dist|tpl|default|defaults)$/', $name) !== 1;
    }

    /** A path whose file is a generated key or certificate, not a build output the repository should carry. */
    private static function isKeyOrCertificate(string $path): bool
    {
        return preg_match('/\.(?:pem|key|pfx|p12|jks|keystore)$|(?:^|\/)(?:id_rsa|id_ed25519|id_ecdsa)$/i', $path) === 1;
    }

    /**
     * The image a failing `COPY --from=` asked for the path from, when that name is not a stage the Dockerfile builds:
     * `--from=nginx:1.27-alpine` names an image outright (a stage name cannot carry `/`, `:` or `@`), and a stage whose `FROM`
     * is its only step (`#6 [engine 1/1] FROM docker.io/nexterm/engine:latest@<digest>`) produces nothing itself. Null when the
     * stage is one the Dockerfile builds, where the stage sentence is the right one.
     */
    private static function imageBehindStage(string $output, string $stage): ?string
    {
        if (strpbrk($stage, '/:@') !== false) {
            return self::imageWithoutDigest($stage);
        }

        if (preg_match('/^#\d+ \['.preg_quote($stage, '/').'\s+1\/1\] FROM (\S+)/m', $output, $m) === 1) {
            return self::imageWithoutDigest($m[1]);
        }

        return null;
    }

    /** An image reference as the Dockerfile writes it: the digest BuildKit appends (`@sha256:…`, masked in telemetry) dropped. */
    private static function imageWithoutDigest(string $ref): string
    {
        return (string) preg_replace('/@.*$/', '', $ref);
    }

    /**
     * The build stage the failing COPY took the missing path from, and that source as the Dockerfile writes it. Read from the
     * step line of the COPY that reported the missing path, and from the failing instruction BuildKit prints with `>>>`, to
     * which it falls back when the log carries no step lines. Null when that COPY reads the checkout, which is what every
     * other missing-path failure does.
     *
     * @return ?array{0: string, 1: string} stage, source
     */
    private static function copyFromStage(string $output, string $path): ?array
    {
        foreach (self::failingInstructions($output, $path) as $instruction) {
            $stageCopy = self::stageCopyOf($instruction, $path);
            if ($stageCopy !== null) {
                return $stageCopy;
            }
        }

        return null;
    }

    /**
     * The source of the failing `COPY` when it climbs out of the build context (`COPY ../vendor /vendor`), else null. Such a
     * path cannot be in the checkout at all, so a build output the reader has to produce first is the wrong advice.
     */
    private static function escapingContextSource(string $output, string $path): ?string
    {
        foreach (self::failingInstructions($output, $path) as $instruction) {
            // A `--from=` source is relative to another stage, where `..` is a path inside that stage, not the context.
            if (preg_match('/^COPY\b(\s.*)$/i', trim($instruction), $copy) !== 1
                || preg_match('/--from=\S+/', $copy[1]) === 1) {
                continue;
            }

            foreach (self::copySources($copy[1]) as $source) {
                if (preg_match('#^(?:\.\./)+#', $source) !== 1) {
                    continue;
                }

                // BuildKit resolves the source against the context root and prints what survives, so `../nerfstream` is
                // reported as `/nerfstream`: the leading `../` segments are what the comparison has to drop.
                if (self::namesThePath((string) preg_replace('#^(?:\.\./)+#', '', $source), $path)) {
                    return $source;
                }
            }
        }

        return null;
    }

    /**
     * The instructions of the build steps that failed on the missing path: their own step lines first, then the instructions
     * BuildKit marks with `>>>` as the fallback for logs that carry no step lines.
     *
     * @return list<string>
     */
    private static function failingInstructions(string $output, string $path): array
    {
        preg_match_all('/^[^\n]*\|\s*>>>\s*(.+)$/m', $output, $marked);

        return array_merge(self::failedStepInstructions($output, $path), $marked[1]);
    }

    /**
     * The instructions BuildKit printed for the steps that failed on the missing path: its `#<id> [<stage> <n>/<m>] <INSTRUCTION>`
     * line, found by the build id that repeats on the matching `#<id> ERROR: … "<path>": not found` line.
     *
     * The `>>>` marker cannot be relied on for that: when several COPY steps fail at once, BuildKit marks only the last one it
     * printed, so the marker can belong to another COPY than the path in the first error.
     *
     * @return list<string>
     */
    private static function failedStepInstructions(string $output, string $path): array
    {
        if (preg_match_all('/^#(\d+) ERROR:[^\n]*?"\/?([^"\n]+)": not found/mi', $output, $errors, PREG_SET_ORDER) === 0) {
            return [];
        }

        $ids = [];
        foreach ($errors as $error) {
            if (self::withoutPathPrefix($error[2]) === self::withoutPathPrefix($path)) {
                $ids[$error[1]] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $instructions = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^#(\d+) \[[^\]]+\]\s+(\S.*)$/', trim($line), $step) === 1 && isset($ids[$step[1]])) {
                $instructions[] = $step[2];
            }
        }

        return $instructions;
    }

    /**
     * The source of the failing `COPY` when the path comes from a build variable the build left empty, with the variable names,
     * else null. BuildKit prints the expansion in its step line (`COPY apps//server ./apps//server`) and collapses the seam in
     * the path it reports (`"/apps/server": not found`), so the source as the Dockerfile writes it — which the `>>>` marker
     * keeps verbatim — is the only place the argument's name survives in the log.
     *
     * @return ?array{0: string, 1: list<string>} source as written, argument names
     */
    private static function emptyBuildArgSource(string $output, string $path): ?array
    {
        foreach (self::failingInstructions($output, $path) as $instruction) {
            // A `--from=` source is read inside another stage, where an empty argument is that stage's own business.
            if (preg_match('/^COPY\b(\s.*)$/i', trim($instruction), $copy) !== 1
                || preg_match('/--from=\S+/', $copy[1]) === 1) {
                continue;
            }

            foreach (self::copySources($copy[1]) as $source) {
                if (str_contains($source, '$') === false) {
                    continue;
                }

                [$expanded, $names] = self::expandedToNothing($source);

                if ($names !== [] && self::namesThePath($expanded, $path)) {
                    return [$source, $names];
                }
            }
        }

        return null;
    }

    /**
     * The source with every build variable replaced by nothing (`apps/${APP}/server` → `apps/server`, the way BuildKit reports
     * the path it lacks) and those variables' names. Nothing when a variable carries a default or an alternative (`${APP:-erp}`,
     * `${APP:+x}`), which an empty argument cannot explain.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function expandedToNothing(string $source): array
    {
        $expanded = '';
        $names = [];

        for ($at = 0, $length = strlen($source); $at < $length; $at++) {
            if ($source[$at] !== '$') {
                $expanded .= $source[$at];

                continue;
            }

            $end = self::endOfVariable($source, $at);
            $reference = substr($source, $at, $end - $at);

            if (preg_match('/^\$(?:\{([A-Za-z_][A-Za-z0-9_]*)\}|([A-Za-z_][A-Za-z0-9_]*))$/', $reference, $variable) !== 1) {
                return ['', []];
            }

            $names[] = $variable[1] !== '' ? $variable[1] : $variable[2];
            $at = $end - 1;
        }

        // An empty argument leaves the separators it sat between, and BuildKit collapses them: `apps//server` → `apps/server`.
        return [(string) preg_replace('#/{2,}#', '/', $expanded), $names];
    }

    /**
     * The stage and source when this instruction is a `COPY --from=` that names the missing path, else null.
     *
     * @return ?array{0: string, 1: string} stage, source
     */
    private static function stageCopyOf(string $instruction, string $path): ?array
    {
        if (preg_match('/^COPY\b(\s.*)$/i', trim($instruction), $copy) !== 1
            || preg_match('/--from=(\S+)/', $copy[1], $from) !== 1) {
            return null;
        }

        foreach (self::copySources($copy[1]) as $source) {
            if (self::namesThePath($source, $path)) {
                return [$from[1], $source];
            }
        }

        return null;
    }

    /**
     * The sources of a COPY instruction: its flags and its destination (the last word) dropped.
     *
     * @return list<string>
     */
    private static function copySources(string $arguments): array
    {
        $words = preg_split('/\s+/', trim((string) preg_replace('/(?:^|\s)--[\w-]+(?:=\S+)?/', ' ', $arguments))) ?: [];
        $words = array_values(array_filter($words, static fn (string $word): bool => $word !== ''));

        return count($words) > 1 ? array_slice($words, 0, -1) : [];
    }

    /**
     * Whether a COPY source names the path the build said it lacks. BuildKit prints the path after expansion, and a Dockerfile
     * writes build variables where it comes from (`${TARGETARCH}`, `$DIR`, `${APP_FAMILY:+"-${APP_FAMILY}"}`), so a variable has
     * to read as "anything" — including nothing, as an empty build argument expands to.
     */
    private static function namesThePath(string $source, string $path): bool
    {
        $source = self::withoutPathPrefix($source);
        $pattern = '';
        $literal = false;

        for ($at = 0, $length = strlen($source); $at < $length; $at++) {
            if ($source[$at] === '$') {
                $at = self::endOfVariable($source, $at) - 1;
                $pattern .= '.*';

                continue;
            }

            $literal = true;
            $pattern .= preg_quote($source[$at], '/');
        }

        // A source that is nothing but a build variable names no path at all, so it cannot be the one that failed.
        return $literal && preg_match('/^'.$pattern.'\/?$/i', self::withoutPathPrefix($path)) === 1;
    }

    /** One path, compared the way BuildKit prints it: without a leading `/` or `./`. */
    private static function withoutPathPrefix(string $path): string
    {
        $path = ltrim($path, '/');

        return str_starts_with($path, './') ? substr($path, 2) : $path;
    }

    /** Where the build variable starting at $at ends: `${NAME}`, `${NAME:-default}` (one level of nesting) or `$NAME`. */
    private static function endOfVariable(string $source, int $at): int
    {
        $length = strlen($source);
        if ($at + 1 >= $length || $source[$at + 1] !== '{') {
            $at++;
            while ($at < $length && (ctype_alnum($source[$at]) || $source[$at] === '_')) {
                $at++;
            }

            return $at;
        }

        for ($depth = 0, $at++; $at < $length; $at++) {
            if ($source[$at] === '{') {
                $depth++;
            } elseif ($source[$at] === '}' && --$depth === 0) {
                return $at + 1;
            }
        }

        return $length;
    }

    /**
     * The first component of $ref when it has capitals and nothing that makes
     * it a real registry address (a dot, a port, `localhost`), else null.
     */
    private static function uppercaseRegistryHost(string $ref): ?string
    {
        $parts = explode('/', $ref);
        if (count($parts) < 2) {
            return null;
        }
        $first = $parts[0];
        if ($first === 'localhost' || strpbrk($first, '.:') !== false || strtolower($first) === $first) {
            return null;
        }

        return $first;
    }

    /** $ref with its repository lowercased; a tag may legitimately carry capitals. */
    private static function lowercaseRepository(string $ref): string
    {
        if (preg_match('/^(.*?)((?::[\w][\w.-]*)?(?:@\S+)?)$/', $ref, $m) !== 1) {
            return strtolower($ref);
        }

        return strtolower($m[1]).$m[2];
    }
}
