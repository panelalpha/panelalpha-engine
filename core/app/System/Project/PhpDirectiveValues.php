<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use Illuminate\Validation\ValidationException;

/**
 * PHP answers a value it cannot read for a typed directive with a log warning and its default, so a save would
 * report success and change nothing. The directives whose type is known are checked here. PHP ignores a name it does
 * not know without a word as well, so a mistyped name (`memroy_limit`) is refused too: the names are the engine's PHP's
 * own (ini_get_all(), as the panel and 1.x checked them), and a directive of an extension that PHP does not load
 * (`xdebug.mode`) is written as given, since the account's PHP may have it.
 */
final class PhpDirectiveValues
{
    private const SIZE = 'size';

    private const INT = 'int';

    private const BOOL = 'bool';

    private const DISPLAY_ERRORS = 'display_errors';

    private const SAMESITE = 'samesite';

    private const TIMEZONE = 'timezone';

    private const ENCODING = 'encoding';

    private const SCRIPT = 'script';

    /** Colon-separated directories; the site's own document root has to be inside one of them. */
    private const BASEDIR = 'basedir';

    /** The engine's PHP build sets it; any other value stops PHP loading what it ships with. */
    private const ENGINE_SET = 'engine_set';

    /** PHP's opcache.interned_strings_buffer when none is set, in MB. */
    private const OPCACHE_INTERNED_DEFAULT_MB = 8;

    /** PHP's opcache.memory_consumption when none is set, in MB. */
    private const OPCACHE_MEMORY_DEFAULT_MB = 128;

    /** What opcache's shared memory needs beyond the interned strings buffer, in MB: 8 is the least PHP itself takes. */
    private const OPCACHE_SCRIPT_ROOM_MB = 8;

    /** The least memory_limit PHP takes: what a script holds when it starts (ZEND_MM_CHUNK_SIZE). */
    private const MEMORY_FLOOR_BYTES = 2 * 1024 * 1024;

    /** The project's home as its own PHP container mounts it. */
    private const HOME_IN_CONTAINER = '/var/www/';

    /** Where PHP keeps uploads and sessions unless told otherwise; open_basedir may name them beside the home. */
    private const TEMPORARY_DIRS = ['/tmp/', '/var/tmp/'];

    /** The PHP server whose vhost names a site's files below HOME_IN_CONTAINER: Apache inside the account's container. */
    private const IN_CONTAINER_SERVER = 'nginx-proxy';

    /**
     * The longest value saved, in bytes, as the panel caps it. A php.ini line that PHP refuses at startup takes every
     * site of the account down (500), though the save itself succeeds.
     */
    public const VALUE_MAX_BYTES = 4096;

    /** @var array<string, string> */
    private const TYPES = [
        'memory_limit' => self::SIZE,
        'upload_max_filesize' => self::SIZE,
        'post_max_size' => self::SIZE,
        'realpath_cache_size' => self::SIZE,

        'max_execution_time' => self::INT,
        'max_input_time' => self::INT,
        'max_input_vars' => self::INT,
        'max_input_nesting_level' => self::INT,
        'max_file_uploads' => self::INT,
        'default_socket_timeout' => self::INT,
        'realpath_cache_ttl' => self::INT,
        'session.gc_maxlifetime' => self::INT,
        'session.cookie_lifetime' => self::INT,
        'pcre.backtrack_limit' => self::INT,
        'pcre.recursion_limit' => self::INT,
        'opcache.memory_consumption' => self::INT,
        'opcache.interned_strings_buffer' => self::INT,
        'opcache.max_accelerated_files' => self::INT,
        'opcache.revalidate_freq' => self::INT,

        'display_startup_errors' => self::BOOL,
        'log_errors' => self::BOOL,
        'html_errors' => self::BOOL,
        'short_open_tag' => self::BOOL,
        'file_uploads' => self::BOOL,
        'allow_url_fopen' => self::BOOL,
        'allow_url_include' => self::BOOL,
        'expose_php' => self::BOOL,
        'implicit_flush' => self::BOOL,
        'ignore_user_abort' => self::BOOL,
        'session.cookie_secure' => self::BOOL,
        'session.cookie_httponly' => self::BOOL,
        'session.use_strict_mode' => self::BOOL,
        'session.use_cookies' => self::BOOL,
        'session.use_only_cookies' => self::BOOL,
        'opcache.enable' => self::BOOL,
        'opcache.enable_cli' => self::BOOL,
        'opcache.validate_timestamps' => self::BOOL,

        'display_errors' => self::DISPLAY_ERRORS,
        'session.cookie_samesite' => self::SAMESITE,
        'date.timezone' => self::TIMEZONE,
        'extension_dir' => self::ENGINE_SET,

        // PHP warns at startup on a name it does not know; for default_charset in php.ini that takes the account's
        // sites down (500).
        'default_charset' => self::ENCODING,
        'internal_encoding' => self::ENCODING,
        'input_encoding' => self::ENCODING,

        // Included before or after every script: a file that is not there stops every request with a fatal error (the
        // caller looks for it, see scriptsToFind()), and one outside the project is not the project's to run.
        'auto_prepend_file' => self::SCRIPT,
        'auto_append_file' => self::SCRIPT,
        'open_basedir' => self::BASEDIR,
    ];

    /**
     * PHP's own directives that exist only from one version on, and those it removed in one, as `version => names`:
     * the engine's PHP knows a name by its own version, and a domain may run another (track_errors refused
     * on PHP 7.4, fiber.stack_size stored for it and ignored).
     */
    private const INTRODUCED = [
        '8.0' => ['zend.exception_string_param_max_len', 'opcache.jit', 'opcache.jit_buffer_size', 'opcache.jit_debug'],
        '8.1' => ['fiber.stack_size'],
        '8.2' => ['error_log_mode'],
        '8.3' => ['zend.max_allowed_stack_size', 'zend.reserved_stack_size'],
    ];

    private const REMOVED = [
        '8.0' => ['track_errors', 'mbstring.func_overload', 'assert.quiet_eval'],
    ];

    /** The words PHP's INI reader takes as a boolean, besides 1 and 0. */
    private const BOOL_WORDS = ['on', 'off', 'true', 'false', 'yes', 'no', 'none'];

    /**
     * Refuses, by directive, each value PHP could not read. A value already stored for the same directive is
     * left alone, so a map read back and saved again with one change still saves.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  array<string, string>  $stored
     * @param  ?\Closure(): ?string  $documentRoot  the domain's, as stored (`/example.com/public_html`), for the example
     *                                              a refused auto_prepend_file or auto_append_file is given; read only then
     * @param  ?\Closure(): string  $phpHome  the home as the account's PHP opens the site's scripts ({@see phpHome()}),
     *                                        which open_basedir has to hold; read only for it
     *
     * @throws ValidationException
     */
    public static function refuseUnreadable(array $settings, array $stored = [], ?\Closure $documentRoot = null, ?\Closure $phpHome = null): void
    {
        $errors = self::opcacheMemoryProblems($settings, $stored);
        foreach ($settings as $directive => $value) {
            if (! is_string($directive) || ! is_string($value)) {
                continue;
            }
            if (array_key_exists($directive, $stored) && $stored[$directive] === $value) {
                continue;
            }
            if (strlen($value) > self::VALUE_MAX_BYTES) {
                $errors['settings.'.$directive] = "{$directive}: the value is ".strlen($value).' bytes long; a PHP setting '
                    .'takes at most '.self::VALUE_MAX_BYTES.' bytes.';

                continue;
            }
            $type = self::TYPES[$directive] ?? null;
            $basedir = $type === self::BASEDIR;
            $problem = self::problem(
                $directive,
                $value,
                $basedir && $documentRoot !== null ? $documentRoot() : null,
                $basedir && $phpHome !== null ? $phpHome() : null,
            );
            if ($problem !== null && $documentRoot !== null && $type === self::SCRIPT) {
                $problem = self::problem($directive, $value, $documentRoot());
            }
            if ($problem !== null) {
                $errors['settings.'.$directive] = $problem;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Refuses each directive name PHP does not know, with `unknown_field`. A name already stored is left alone, so a
     * map read back and saved again still saves; so is a dotted name whose extension the engine's PHP does not load.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  array<string, string>  $stored
     * @param  list<string>|null  $known  PHP's directive names; null: this PHP's own ({@see namesOf()} for a version)
     *
     * @throws ProblemException
     */
    public static function refuseUnknownNames(array $settings, array $stored = [], ?array $known = null): void
    {
        $known ??= array_keys(ini_get_all(null, false) ?: []);
        $names = array_flip($known) + self::TYPES;
        $extensions = [];
        // A directive one PHP version has and another has not is PHP's own, never an extension it does not load.
        foreach ([...$known, ...array_merge(...array_values(self::INTRODUCED), ...array_values(self::REMOVED))] as $name) {
            if (($dot = strpos($name, '.')) !== false) {
                $extensions[substr($name, 0, $dot)] = true;
            }
        }

        $problems = [];
        foreach (array_keys($settings) as $directive) {
            $directive = (string) $directive;
            if (isset($names[$directive]) || array_key_exists($directive, $stored)) {
                continue;
            }
            $dot = strpos($directive, '.');
            if ($dot !== false && $dot > 0 && ! isset($extensions[substr($directive, 0, $dot)])) {
                continue;
            }
            $problems[] = [
                'field' => 'settings.'.$directive,
                'code' => 'unknown_field',
                'message' => "`{$directive}` is not a PHP directive; PHP would ignore it. Check the name, for example memory_limit.",
            ];
        }

        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    /**
     * The directive names PHP $phpVersion knows: $known (the engine's PHP's when null) with the names PHP itself added
     * after that version left out and those it removed since put back. As $known for a version that is not one.
     *
     * @param  list<string>|null  $known
     * @return list<string>
     */
    public static function namesOf(?string $phpVersion, ?array $known = null): array
    {
        $known ??= array_keys(ini_get_all(null, false) ?: []);
        if ($phpVersion === null || preg_match('/^\d+\.\d+$/', $phpVersion) !== 1) {
            return $known;
        }

        $names = array_flip($known);
        foreach (self::INTRODUCED as $since => $introduced) {
            foreach ($introduced as $name) {
                if (version_compare($phpVersion, $since, '>=')) {
                    $names[$name] = true;
                } else {
                    unset($names[$name]);
                }
            }
        }
        foreach (self::REMOVED as $since => $removed) {
            foreach ($removed as $name) {
                if (version_compare($phpVersion, $since, '<')) {
                    $names[$name] = true;
                } else {
                    unset($names[$name]);
                }
            }
        }

        return array_map('strval', array_keys($names));
    }

    /**
     * Refuses, with `system_only`, each directive PHP takes only from php.ini (PHP_INI_SYSTEM, such as
     * disable_functions): a `.user.ini` holding it is read without an error and the value is never applied, so a save
     * would report success and protect nothing. A value already stored as it is is left alone, as in refuseUnreadable(),
     * and so is a name the engine's PHP does not know (an extension it does not load).
     *
     * @param  array<array-key, mixed>  $settings
     * @param  array<string, string>  $stored
     * @param  array<string, int>|null  $access  directive => PHP's access mask; null: this PHP's own (ini_get_all())
     *
     * @throws ProblemException
     */
    public static function refuseSystemOnly(array $settings, array $stored = [], ?array $access = null): void
    {
        if ($access === null) {
            $access = [];
            foreach (ini_get_all(null, true) ?: [] as $name => $details) {
                $access[$name] = (int) ($details['access'] ?? INI_ALL);
            }
        }

        $problems = [];
        foreach ($settings as $directive => $value) {
            $directive = (string) $directive;
            if (! isset($access[$directive]) || ($access[$directive] & (INI_USER | INI_PERDIR)) !== 0) {
                continue;
            }
            if (array_key_exists($directive, $stored) && $stored[$directive] === $value) {
                continue;
            }
            $problems[] = [
                'field' => 'settings.'.$directive,
                'code' => 'system_only',
                'message' => "`{$directive}` is read only from php.ini; PHP ignores it in a domain's .user.ini, so it would not apply.",
            ];
        }

        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    /**
     * The include directives among the settings that name a file, with the path as the project's PHP sees it, for the
     * caller to look for: a missing one stops every request with a fatal error. A value already stored is left alone,
     * as in refuseUnreadable().
     *
     * @param  array<array-key, mixed>  $settings
     * @param  array<string, string>  $stored
     * @return array<string, string> directive => path
     */
    public static function scriptsToFind(array $settings, array $stored = []): array
    {
        $scripts = [];
        foreach ($settings as $directive => $value) {
            if (! is_string($directive) || ! is_string($value) || (self::TYPES[$directive] ?? null) !== self::SCRIPT) {
                continue;
            }
            if (array_key_exists($directive, $stored) && $stored[$directive] === $value) {
                continue;
            }
            $path = trim($value);
            if ($path !== '' && strtolower($path) !== 'none' && self::isProjectScript($path)) {
                $scripts[$directive] = $path;
            }
        }

        return $scripts;
    }

    public static function missingScript(string $directive, string $path): string
    {
        return "{$directive}: \"{$path}\" is not a file in the project. PHP would include it in every request and fail "
            .'with a fatal error, so the site would answer 500. Upload the file first, or leave the value empty.';
    }

    /**
     * The home as the account's PHP opens a site's scripts. The account's container mounts it at both /var/www and its
     * own path, but open_basedir is checked against the path the web server hands PHP: every vhost but the in-container
     * Apache's names `/home/<user>/<domain>/...`, so `/var/www` alone fails every request with 500.
     */
    public static function phpHome(string $phpServingWebserver, string $username): string
    {
        return $phpServingWebserver === self::IN_CONTAINER_SERVER ? self::HOME_IN_CONTAINER : '/home/'.$username.'/';
    }

    /**
     * Null when PHP reads the value, else what the directive takes.
     *
     * @param  ?string  $phpHome  for open_basedir: {@see phpHome()}; the container mount when not given
     */
    public static function problem(string $directive, string $value, ?string $documentRoot = null, ?string $phpHome = null): ?string
    {
        $type = self::TYPES[$directive] ?? null;
        if ($type === null) {
            return null;
        }

        $trimmed = trim($value);
        if (in_array($type, [self::SIZE, self::INT], true) && preg_match('/^[+-]?\d/', $trimmed) === 1 && ! self::fitsPhpInteger($trimmed)) {
            return "{$directive}: \"{$value}\" is too large: PHP reads it into a 64-bit number, which it overflows, so it "
                .'warns on every request and uses a wrong value. Use a smaller number'.($directive === 'memory_limit' ? ', or -1 for no limit.' : '.');
        }
        if ($directive === 'memory_limit' && self::isSize($trimmed) && self::isBelowMemoryFloor($trimmed)) {
            return "memory_limit: \"{$value}\" is not a limit PHP can use: below 2M (other than -1, no limit) PHP ignores it "
                .'and keeps its default. Use at least 2M, or -1 for no limit.';
        }
        if ($type === self::ENGINE_SET) {
            return "{$directive} is set by the engine for the PHP it ships, and is not changed here: PHP looks for every "
                .'extension it loads in that directory, so another one leaves PHP without them.';
        }
        $valid = match ($type) {
            self::SIZE => self::isSize($trimmed),
            self::INT => preg_match('/^[+-]?\d+$/', $trimmed) === 1,
            self::BOOL => self::isBool($trimmed),
            self::DISPLAY_ERRORS => self::isBool($trimmed) || in_array(strtolower($trimmed), ['stderr', 'stdout'], true),
            self::SAMESITE => in_array(strtolower($trimmed), ['', 'strict', 'lax', 'none'], true),
            self::TIMEZONE => self::isTimezone($trimmed),
            self::ENCODING => self::isEncoding($trimmed),
            self::SCRIPT => self::isProjectScript($trimmed),
            self::BASEDIR => self::staysInTheHome($trimmed, $phpHome) && self::holdsDocumentRoot($trimmed, $documentRoot, $phpHome),
        };

        return $valid ? null : "{$directive}: \"{$value}\" is not a valid value. ".self::accepted($directive, $type, $documentRoot, $phpHome);
    }

    private static function accepted(string $directive, string $type, ?string $documentRoot, ?string $phpHome): string
    {
        return match ($type) {
            self::SIZE => 'It takes a size: a whole number of bytes, optionally followed by K, M or G, for example 256M'
                .($directive === 'memory_limit' ? ', or -1 for no limit.' : '.'),
            self::INT => 'It takes a whole number, for example 300.',
            self::BOOL => 'It takes On or Off (also 1/0, true/false, yes/no).',
            self::DISPLAY_ERRORS => 'It takes On or Off (also 1/0, true/false, yes/no), stderr or stdout.',
            self::SAMESITE => 'It takes Strict, Lax, None or an empty value.',
            self::SCRIPT => 'It takes a PHP file inside the project, as its PHP sees it ('.self::scriptExample($documentRoot)
                .'), or an empty value.',
            self::BASEDIR => 'It takes directories separated by colons, each inside the project\'s home ('
                .rtrim($phpHome ?? self::HOME_IN_CONTAINER, '/').') or /tmp, one of which holds the site\'s document root as its '
                .'PHP sees it ('.self::documentRootAsPhpOpensIt($documentRoot, $phpHome).'), for example '
                .self::documentRootAsPhpOpensIt($documentRoot, $phpHome).':/tmp, or an empty value. Outside it, PHP refuses '
                .'to run the site\'s own scripts and every request answers 500.',
            self::ENCODING => 'It takes a character encoding PHP knows, for example UTF-8, or an empty value.',
            default => 'It takes a timezone identifier, for example Europe/Warsaw or UTC.',
        };
    }

    /**
     * A file in the domain's document root as the project's PHP container mounts it: a domain's files are under its own
     * directory of the home, so `/var/www/public_html/...` is not one.
     */
    private static function scriptExample(?string $documentRoot): string
    {
        $root = trim((string) $documentRoot, '/');

        return self::HOME_IN_CONTAINER.($root === '' ? '<domain>/public_html' : $root).'/prepend.php';
    }

    /** The domain's document root below $phpHome (the container mount when not given); the home itself when it is not known. */
    private static function documentRootAsPhpOpensIt(?string $documentRoot, ?string $phpHome): string
    {
        $root = trim((string) $documentRoot, '/');

        return rtrim(($phpHome ?? self::HOME_IN_CONTAINER).$root, '/');
    }

    /**
     * Whether every directory open_basedir names is the project's own, at either path its container mounts the home, or
     * a temporary one: `/` or `/home` hold the document root too, but let PHP open any file the container can reach.
     */
    private static function staysInTheHome(string $value, ?string $phpHome): bool
    {
        $allowed = array_unique([self::HOME_IN_CONTAINER, $phpHome ?? self::HOME_IN_CONTAINER, ...self::TEMPORARY_DIRS]);
        foreach (explode(':', $value) as $dir) {
            $dir = trim($dir);
            if ($dir === '') {
                continue;
            }
            if (! str_starts_with($dir, '/') || in_array('..', explode('/', $dir), true)) {
                return false;
            }
            $dir = rtrim($dir, '/').'/';
            foreach ($allowed as $root) {
                if (str_starts_with($dir, $root)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Whether open_basedir lets PHP read the site's own scripts: empty sets no limit, and otherwise one directory has to
     * hold the document root, or the site fails on its next request.
     */
    private static function holdsDocumentRoot(string $value, ?string $documentRoot, ?string $phpHome): bool
    {
        if ($value === '') {
            return true;
        }
        $needed = self::documentRootAsPhpOpensIt($documentRoot, $phpHome).'/';
        foreach (explode(':', $value) as $dir) {
            $dir = trim($dir);
            if ($dir === '' || ! str_starts_with($dir, '/') || str_contains($dir, '/..')) {
                continue;
            }
            if (str_starts_with($needed, rtrim($dir, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * opcache keeps its interned strings buffer inside its shared memory. PHP ignores an opcache.memory_consumption below
     * 8 (MB) with a log warning only, and one that leaves no room beside the buffer (8, with the default 8 MB buffer)
     * makes every PHP worker die at start with "Insufficient shared memory for interned strings buffer", so the whole
     * project answers 503. The map is the whole php.ini set; a pair stored as it is is left alone, and so is a set that
     * turns opcache off.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  array<string, string>  $stored
     * @return array<string, string> field => problem
     */
    public static function opcacheMemoryProblems(array $settings, array $stored): array
    {
        $memory = $settings['opcache.memory_consumption'] ?? null;
        $interned = $settings['opcache.interned_strings_buffer'] ?? null;
        $enable = $settings['opcache.enable'] ?? null;
        $off = is_string($enable) && in_array(strtolower(trim($enable)), ['', '0', 'off', 'false', 'no', 'none'], true);
        if ($off || (! is_string($memory) && ! is_string($interned))) {
            return [];
        }
        if (($stored['opcache.memory_consumption'] ?? null) === $memory && ($stored['opcache.interned_strings_buffer'] ?? null) === $interned) {
            return [];
        }
        $memoryMb = is_string($memory) ? self::wholeNumber($memory) : self::OPCACHE_MEMORY_DEFAULT_MB;
        $internedMb = is_string($interned) ? self::wholeNumber($interned) : self::OPCACHE_INTERNED_DEFAULT_MB;
        if ($memoryMb === null || $internedMb === null) {
            return [];
        }
        $least = max($internedMb, 0) + self::OPCACHE_SCRIPT_ROOM_MB;
        if ($memoryMb >= $least) {
            return [];
        }
        $field = is_string($memory) ? 'opcache.memory_consumption' : 'opcache.interned_strings_buffer';

        return ['settings.'.$field => "opcache.memory_consumption: {$memoryMb} (MB) is too small for an interned strings "
            ."buffer of {$internedMb} MB: opcache needs at least {$least} MB here, or PHP ignores the value (below 8) or "
            .'cannot start its workers and the site answers 503. Use at least '.$least.', a smaller '
            .'opcache.interned_strings_buffer, or opcache.enable = 0 to turn opcache off.'];
    }

    /** The value as PHP's INI reader takes a whole number, or null when it is not one (the format check says why). */
    private static function wholeNumber(string $value): ?int
    {
        $trimmed = trim($value);

        return preg_match('/^[+-]?\d{1,9}$/', $trimmed) === 1 ? (int) $trimmed : null;
    }

    /** A whole number with at most one K, M or G multiplier, as PHP reads a quantity without a warning. */
    private static function isSize(string $value): bool
    {
        return preg_match('/^[+-]?\d+\s*[KMGkmg]?$/', $value) === 1;
    }

    /**
     * Whether a whole number, with an optional K, M or G, stays within PHP's 64-bit integer once multiplied. Anything
     * else is left to the format check.
     */
    private static function fitsPhpInteger(string $value): bool
    {
        if (preg_match('/^[+-]?0*(\d+)\s*([KMGkmg]?)$/', $value, $m) !== 1) {
            return true;
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($m[1]) !== strlen($max) ? strlen($m[1]) > strlen($max) : strcmp($m[1], $max) > 0) {
            return false;
        }
        $multiplier = match (strtoupper($m[2])) {
            'K' => 1024,
            'M' => 1024 * 1024,
            'G' => 1024 * 1024 * 1024,
            default => 1,
        };

        return (int) $m[1] <= intdiv(PHP_INT_MAX, $multiplier);
    }

    /**
     * PHP refuses a memory_limit below the memory a script already holds when it starts (one 2 MB heap chunk, even
     * for `0`), and a negative one other than -1, with a warning only: the request runs with the default.
     */
    private static function isBelowMemoryFloor(string $size): bool
    {
        preg_match('/^([+-]?\d+)\s*([KMGkmg]?)$/', $size, $m);
        $bytes = (int) $m[1] * match (strtoupper($m[2])) {
            'K' => 1024,
            'M' => 1024 * 1024,
            'G' => 1024 * 1024 * 1024,
            default => 1,
        };

        return $bytes < 0 ? $bytes !== -1 : $bytes < self::MEMORY_FLOOR_BYTES;
    }

    private static function isBool(string $value): bool
    {
        return $value === '' || $value === '0' || $value === '1' || in_array(strtolower($value), self::BOOL_WORDS, true);
    }

    /** Empty (nothing included), or an absolute path below the project's home with no step out of it. */
    private static function isProjectScript(string $value): bool
    {
        if ($value === '' || strtolower($value) === 'none') {
            return true;
        }
        if (! str_starts_with($value, self::HOME_IN_CONTAINER) || strlen($value) === strlen(self::HOME_IN_CONTAINER)) {
            return false;
        }

        return ! in_array('..', explode('/', $value), true);
    }

    /** A name mbstring resolves, as PHP looks it up: the encoding's own, its MIME name or an alias, in any case. */
    private static function isEncoding(string $value): bool
    {
        if ($value === '' || ! function_exists('mb_list_encodings')) {
            return true;
        }
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach (mb_list_encodings() as $encoding) {
                $mime = @mb_preferred_mime_name($encoding);
                foreach ([$encoding, ...(is_string($mime) ? [$mime] : []), ...mb_encoding_aliases($encoding)] as $name) {
                    $names[strtolower($name)] = true;
                }
            }
        }

        return isset($names[strtolower($value)]);
    }

    private static function isTimezone(string $value): bool
    {
        $lower = strtolower($value);
        foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $identifier) {
            if (strtolower($identifier) === $lower) {
                return true;
            }
        }

        return false;
    }
}
