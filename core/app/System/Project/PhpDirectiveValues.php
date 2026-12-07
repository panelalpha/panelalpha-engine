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

    private const SCRIPT = 'script';

    /** The project's home as its own PHP container mounts it. */
    private const HOME_IN_CONTAINER = '/var/www/';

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

        // Included before or after every script: a file that is not there stops every request with a fatal error, and
        // one outside the project is not the project's to run.
        'auto_prepend_file' => self::SCRIPT,
        'auto_append_file' => self::SCRIPT,
    ];

    /** The words PHP's INI reader takes as a boolean, besides 1 and 0. */
    private const BOOL_WORDS = ['on', 'off', 'true', 'false', 'yes', 'no', 'none'];

    /**
     * Refuses, by directive, each value PHP could not read. A value already stored for the same directive is
     * left alone, so a map read back and saved again with one change still saves.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  array<string, string>  $stored
     *
     * @throws ValidationException
     */
    public static function refuseUnreadable(array $settings, array $stored = []): void
    {
        $errors = [];
        foreach ($settings as $directive => $value) {
            if (! is_string($directive) || ! is_string($value)) {
                continue;
            }
            if (array_key_exists($directive, $stored) && $stored[$directive] === $value) {
                continue;
            }
            $problem = self::problem($directive, $value);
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
     * @param  list<string>|null  $known  PHP's directive names; null: this PHP's own
     *
     * @throws ProblemException
     */
    public static function refuseUnknownNames(array $settings, array $stored = [], ?array $known = null): void
    {
        $known ??= array_keys(ini_get_all(null, false) ?: []);
        $names = array_flip($known) + self::TYPES;
        $extensions = [];
        foreach ($known as $name) {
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

    /** Null when PHP reads the value, else what the directive takes. */
    public static function problem(string $directive, string $value): ?string
    {
        $type = self::TYPES[$directive] ?? null;
        if ($type === null) {
            return null;
        }

        $trimmed = trim($value);
        $valid = match ($type) {
            self::SIZE => self::isSize($trimmed),
            self::INT => preg_match('/^[+-]?\d+$/', $trimmed) === 1,
            self::BOOL => self::isBool($trimmed),
            self::DISPLAY_ERRORS => self::isBool($trimmed) || in_array(strtolower($trimmed), ['stderr', 'stdout'], true),
            self::SAMESITE => in_array(strtolower($trimmed), ['', 'strict', 'lax', 'none'], true),
            self::TIMEZONE => self::isTimezone($trimmed),
            self::SCRIPT => self::isProjectScript($trimmed),
        };

        return $valid ? null : "{$directive}: \"{$value}\" is not a valid value. ".self::accepted($directive, $type);
    }

    private static function accepted(string $directive, string $type): string
    {
        return match ($type) {
            self::SIZE => 'It takes a size: a whole number of bytes, optionally followed by K, M or G, for example 256M'
                .($directive === 'memory_limit' ? ', or -1 for no limit.' : '.'),
            self::INT => 'It takes a whole number, for example 300.',
            self::BOOL => 'It takes On or Off (also 1/0, true/false, yes/no).',
            self::DISPLAY_ERRORS => 'It takes On or Off (also 1/0, true/false, yes/no), stderr or stdout.',
            self::SAMESITE => 'It takes Strict, Lax, None or an empty value.',
            self::SCRIPT => 'It takes a PHP file inside the project, as its PHP sees it ('.self::HOME_IN_CONTAINER
                .'public_html/prepend.php), or an empty value.',
            default => 'It takes a timezone identifier, for example Europe/Warsaw or UTC.',
        };
    }

    /** A whole number with at most one K, M or G multiplier, as PHP reads a quantity without a warning. */
    private static function isSize(string $value): bool
    {
        return preg_match('/^[+-]?\d+\s*[KMGkmg]?$/', $value) === 1;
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
