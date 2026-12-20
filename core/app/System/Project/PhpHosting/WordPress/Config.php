<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Exceptions\ProblemException;
use App\System\Project\Dind\AppDatabase;

/**
 * `wp config list|get|set|delete`, which read wp-config.php without loading WordPress, and `config create`.
 * The type picks constants (the default), variables such as $table_prefix, or all.
 */
final class Config
{
    public const TYPES = ['constant', 'variable', 'all'];

    /**
     * The longest value WP-CLI writes and reads back: its wp-config reader stops at the PCRE limits, and its writer at
     * the pattern size, before this length is reached.
     */
    public const MAX_VALUE_LENGTH = 16384;

    /** The problem code of a raw value that is not one PHP literal. */
    public const RAW_NOT_LITERAL = 'raw_value_not_literal';

    /**
     * A raw value WP-CLI writes as it is: true, false or null, a number, or a quoted string with no backslash (WP-CLI
     * would drop one, see writableValue()) and, in double quotes, no variable to expand. An integer with a leading 0
     * is octal in PHP, so 08 is a parse error, while 08.5 and 08e1 are floats.
     */
    private const PHP_LITERAL = '/^\s*(?:true|false|null|[-+]?(?:(?:\d+\.\d*|\.\d+)(?:[eE][-+]?\d+)?|\d+[eE][-+]?\d+|0[0-7]*|[1-9]\d*)|\'[^\'\\\\]*\'|"[^"\\\\$]*")\s*$/Di';

    /** The longest name set() writes, as a new entry's name is capped where it is created. */
    public const MAX_NAME_LENGTH = 255;

    public function __construct(
        private WpCli $cli,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $type = 'constant'): array
    {
        $this->assertType($type);
        $result = $this->cli->runOrFail(['config', 'list', '--format=json']);

        $entries = [];
        foreach (JsonOutput::decode($result['stdout']) as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ($type !== 'all' && ($row['type'] ?? null) !== $type) {
                continue;
            }
            $entries[] = $row;
        }

        return $entries;
    }

    /**
     * {@see list()} for a caller: the database password and every key and salt read as no value, marked masked.
     *
     * @return list<array<string, mixed>>
     */
    public function listMasked(string $type = 'constant'): array
    {
        return array_map(
            static fn (array $row): array => self::isSecret((string) ($row['name'] ?? '')) ? self::masked($row) : $row,
            $this->list($type),
        );
    }

    /**
     * {@see get()} for a caller: a secret {@see listMasked()} masks reads as no value, once it is known to be defined.
     *
     * @return array{constant: string, value: mixed, masked?: true}
     */
    public function getMasked(string $name, string $type = 'constant'): array
    {
        $entry = $this->get($name, $type);

        return self::isSecret($name) ? self::masked($entry) : $entry;
    }

    /** The database password and the authentication keys and salts, which sign every login cookie of the site. */
    public static function isSecret(string $name): bool
    {
        return preg_match('/^(DB_PASSWORD|\w*_KEY|\w*_SALT)$/i', $name) === 1;
    }

    /**
     * @template T of array<string, mixed>
     *
     * @param  T  $entry
     * @return T
     */
    private static function masked(array $entry): array
    {
        return [...$entry, 'value' => null, 'masked' => true];
    }

    /**
     * The value as wp-config.php defines it, read as JSON: a string, a boolean, a number, an array or null.
     *
     * @return array{constant: string, value: mixed}
     */
    public function get(string $name, string $type = 'constant'): array
    {
        $this->assertType($type);

        return [
            'constant' => $name,
            'value' => $this->readValue(['config', 'get', WpCli::positional($name), '--type='.$type]),
        ];
    }

    /**
     * With type all, WP-CLI updates whichever of the constant and the variable exists, and adds a constant otherwise.
     *
     * @return array{constant: string, value: string, message: string}
     */
    public function set(string $name, string $value, bool $raw = false, string $type = 'constant'): array
    {
        $this->assertType($type);
        self::assertValueLength($value);
        if ($raw) {
            self::assertPhpLiteral($value);
        }
        if (ltrim($name, '$') === 'table_prefix') {
            self::refuseTablePrefixConstant($type);
            $this->assertTablesUsePrefix($value);
        }
        [$written, $raw] = self::writableValue($value, $raw);
        $args = ['config', 'set', WpCli::positional($name), $written, '--type='.$type];
        if ($raw) {
            $args[] = '--raw';
        }
        self::assertWritableName($name);
        $result = $this->cli->runOrFail($args);

        return [
            'constant' => $name,
            'value' => $value,
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * An existing file fails without force, WP-CLI checks the database without skip_check, a database or user of the
     * project named without its prefix gets it, and {@see defaultDatabaseHost()} picks a missing dbhost;
     * {@see WpCli::createConfigFile()} keeps the file private.
     *
     * @param array{
     *     dbname: string,
     *     dbuser: string,
     *     dbpass?: string,
     *     dbhost?: string,
     *     dbprefix?: string,
     *     dbcharset?: string,
     *     dbcollate?: string,
     *     locale?: string,
     *     force?: bool,
     *     skip_check?: bool,
     * } $fields
     * @return array{message: string}
     */
    public function create(array $fields): array
    {
        [$fields['dbname'], $fields['dbuser']] = $this->cli->storedDatabaseLogin($fields['dbname'], $fields['dbuser']);
        $fields['dbhost'] ??= $this->defaultDatabaseHost();
        if (! empty($fields['force'])) {
            $this->assertOverwriteKeepsSite($fields['dbname'], $fields['dbprefix'] ?? 'wp_');
        }
        $options = [];
        foreach (['dbname', 'dbuser', 'dbpass', 'dbhost', 'dbprefix', 'dbcharset', 'dbcollate', 'locale'] as $key) {
            if (isset($fields[$key])) {
                self::assertValueLength((string) $fields[$key]);
                $options[] = "--{$key}=".$fields[$key];
            }
        }
        if (! empty($fields['force'])) {
            $options[] = '--force';
        }
        if (! empty($fields['skip_check'])) {
            $options[] = '--skip-check';
        }
        $result = $this->cli->createConfigFile($options);

        return [
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * PHP hosting: the projects' MySQL server, as the engine's installer writes (localhost is the PHP container there).
     * Own containers: the host wp-config.php already names, its compose database service; without one null, WP-CLI's localhost.
     */
    private function defaultDatabaseHost(): ?string
    {
        if (! $this->cli->runsInContainer()) {
            return AppDatabase::hostname();
        }

        $current = $this->cli->run(['config', 'get', 'DB_HOST']);
        $host = trim($current['stdout']);

        return $current['exit_code'] === 0 && $host !== '' ? $host : null;
    }

    /**
     * The entries wp-config.php cannot load WordPress without: the database login, ABSPATH and $table_prefix. Removing
     * one takes the site down at once, and the database password could never be read back to put it again.
     */
    public const REQUIRED = [
        'constant' => ['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'ABSPATH'],
        'variable' => ['table_prefix'],
    ];

    /**
     * A {@see REQUIRED} entry is refused with 422 and nothing is changed; its value can still be set.
     *
     * @return array{constant: string, message: string}
     */
    public function delete(string $name, string $type = 'constant'): array
    {
        $this->assertType($type);
        self::refuseRequired($name, $type);
        $result = $this->cli->runOrFail(
            ['config', 'delete', WpCli::positional($name), '--type='.$type],
        );

        return [
            'constant' => $name,
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * WP-CLI would read a value starting with '-' as an option, so it goes as the raw PHP that writes the same
     * wp-config.php line. WP-CLI's preg_replace() also halves backslashes, so such a value goes as a double-quoted
     * PHP string with no backslash of its own ({@see doubleQuoted()}).
     *
     * @return array{string, bool}
     */
    private static function writableValue(string $value, bool $raw): array
    {
        if (! $raw && str_contains($value, '\\')) {
            return [self::doubleQuoted($value), true];
        }
        if (! str_starts_with($value, '-')) {
            return [$value, $raw];
        }

        return [$raw ? '('.$value.')' : var_export($value, true), true];
    }

    /**
     * The PHP string literal of $value with each backslash, double quote, dollar sign and control character written as
     * \xNN: nothing in it means anything to preg_replace(), and it never ends in a backslash, so WP-CLI also finds where
     * the value ends when it reads the line again.
     */
    private static function doubleQuoted(string $value): string
    {
        return '"'.preg_replace_callback(
            '/[\\\\"$\x00-\x1f\x7f]/',
            fn (array $match): string => sprintf('\\x%02x', ord($match[0])),
            $value
        ).'"';
    }

    /**
     * A value JSON cannot carry, such as a string that is not UTF-8, reads as the plain output prints it.
     *
     * @param  list<string>  $args
     */
    private function readValue(array $args): mixed
    {
        $value = json_decode(trim($this->cli->runOrFail([...$args, '--format=json'])['stdout']), true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $value;
        }

        return trim($this->cli->runOrFail($args)['stdout']);
    }

    /**
     * WordPress reads every table through $table_prefix: a prefix with characters it refuses stops the site, and one no
     * table uses sends every visitor to the installer, where anyone can set up a new site and its administrator. A
     * prefix is set only when the site's database has its options table.
     */
    private function assertTablesUsePrefix(string $prefix): void
    {
        if (preg_match('/^[A-Za-z0-9_]*$/D', $prefix) !== 1) {
            throw new Exception("'{$prefix}' cannot be the table prefix: WordPress allows only letters, digits and _.");
        }
        $result = $this->cli->run(['db', 'tables', $prefix.'options', '--all-tables']);
        if ($result['exit_code'] !== 0 || trim($result['stdout']) !== $prefix.'options') {
            throw new Exception(
                "No table of this site's database uses the prefix '{$prefix}' ({$prefix}options is missing), so WordPress"
                .' would start its installer. Rename the tables first.'
            );
        }
    }

    /**
     * Overwriting the wp-config.php of an installed site with a prefix its tables do not use sends every visitor to
     * the installer on the live database, as {@see assertTablesUsePrefix()} refuses for set(). No wp-config.php yet
     * (WP-CLI also finds one in the directory above), one that names another database, or a site that is not
     * installed has no tables to keep.
     */
    private function assertOverwriteKeepsSite(string $database, string $prefix): void
    {
        $currentDatabase = $this->cli->run(['config', 'get', 'DB_NAME']);
        if ($currentDatabase['exit_code'] !== 0 || trim($currentDatabase['stdout']) !== $database) {
            return;
        }
        $currentPrefix = $this->cli->run(['config', 'get', 'table_prefix', '--type=variable']);
        $current = trim($currentPrefix['stdout']);
        if ($currentPrefix['exit_code'] !== 0 || $current === $prefix) {
            return;
        }
        $installed = $this->cli->run(['db', 'tables', $current.'options', '--all-tables']);
        if ($installed['exit_code'] !== 0 || trim($installed['stdout']) !== $current.'options') {
            return;
        }
        $this->assertTablesUsePrefix($prefix);
    }

    /** WordPress reads only the $table_prefix variable; a constant of that name beside it makes type all ambiguous. */
    private static function refuseTablePrefixConstant(string $type): void
    {
        if ($type === 'constant') {
            throw new Exception('table_prefix is a variable in wp-config.php, not a constant: set it with type variable.');
        }
    }

    private static function refuseRequired(string $name, string $type): void
    {
        foreach (self::REQUIRED as $entryType => $names) {
            if (($type === $entryType || $type === 'all') && in_array(ltrim($name, '$'), $names, true)) {
                throw new Exception(
                    "{$name} cannot be deleted: WordPress needs it in wp-config.php to load the site. Set a new value instead."
                );
            }
        }
    }

    private function assertType(string $type): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new Exception("Invalid wp-config type: {$type}.");
        }
    }

    /**
     * The name goes into wp-config.php as PHP: `define( 'NAME', ... )` or `$name = ...`. Anything but a PHP identifier,
     * or a 5 000-character one, was written as given.
     */
    private static function assertWritableName(string $name): void
    {
        $identifier = str_starts_with($name, '$') ? substr($name, 1) : $name;
        if (strlen($identifier) <= self::MAX_NAME_LENGTH && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) === 1) {
            return;
        }

        $shown = mb_strimwidth($name, 0, 40, '...');
        throw new Exception(
            "'{$shown}' cannot be a wp-config.php name: use letters, digits and _, not starting with a digit, "
            .'at most '.self::MAX_NAME_LENGTH.' characters.'
        );
    }

    /**
     * Anything but a PHP literal is refused before the file is touched: a bare `ok` would write
     * `define( 'C', ok );`, a fatal error in PHP 8.
     *
     * @throws ProblemException 422 on value
     */
    private static function assertPhpLiteral(string $value): void
    {
        if (preg_match(self::PHP_LITERAL, $value) === 1) {
            return;
        }

        throw ProblemException::one(
            'value',
            self::RAW_NOT_LITERAL,
            'A raw value must be one PHP literal: true, false, null, a number, or a quoted string without a backslash '
            .'or, in double quotes, a $. Send anything else without raw, and it is written as a string.'
        );
    }

    /** A longer value is one the list cannot read back, so it is refused before anything is written. */
    private static function assertValueLength(string $value): void
    {
        if (strlen($value) > self::MAX_VALUE_LENGTH) {
            throw new Exception(
                'A wp-config.php value can be at most '.self::MAX_VALUE_LENGTH.' bytes; this one is '.strlen($value).'.'
            );
        }
    }
}
