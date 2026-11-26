<?php

namespace App\Lib\Deploy;

use App\Lib\Deploy\Env\ComposeEnvFiles;
use App\Lib\Deploy\Env\EnvExampleCopies;

/**
 * Reading, merging and writing a project's `.env`, round-trip: comments, blank lines and key order
 * survive. Which files a checkout is missing is {@see EnvExampleCopies}'s question.
 */
class EnvFile
{
    /**
     * An env file's text as UTF-8: a UTF-8 BOM dropped, UTF-16 with a BOM converted.
     * Null when NUL bytes remain, since Compose refuses such a file.
     */
    public static function asUtf8(string $raw): ?string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            $from = $raw[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE';
            $raw = (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', $from);
        }

        return str_contains($raw, "\0") ? null : $raw;
    }

    /**
     * @return array<int, array<string, string>>
     */
    public static function parse(string $contents): array
    {
        $rows = [];
        $lines = preg_split("/\r\n|\n|\r/", $contents) ?: [];
        $lastIndex = count($lines) - 1;
        foreach ($lines as $index => $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '') {
                if ($index === $lastIndex) {
                    continue;
                }
                $rows[] = ['type' => 'blank'];

                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                $rows[] = ['type' => 'comment', 'text' => $line];

                continue;
            }
            $row = self::variableRow($line);
            if ($row !== null) {
                $rows[] = $row;

                continue;
            }
            $rows[] = ['type' => 'comment', 'text' => $line];
        }

        return $rows;
    }

    /**
     * `KEY = "v"` is accepted by Compose's dotenv too; single quotes keep `$` literal, so a rewrite does too.
     *
     * @return array<string, string|true>|null
     */
    private static function variableRow(string $line): ?array
    {
        if (! preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=[ \t]*(.*)$/s', $line, $m)) {
            return null;
        }
        $row = [
            'type' => 'variable',
            'key' => $m[1],
            'value' => self::unquote($m[2]),
        ];
        if (self::isSingleQuoted($m[2])) {
            $row['literal'] = true;
        }

        return $row;
    }

    private static function isSingleQuoted(string $raw): bool
    {
        $quoted = self::quotedValue($raw);

        return $quoted !== null
            ? $quoted[0] === "'"
            : strlen($raw) >= 2 && $raw[0] === "'" && str_ends_with($raw, "'");
    }

    /**
     * A quoted value and what follows it on the line when that is only blanks and a comment, as Compose's
     * dotenv reads `LOG_RETENTION='14'   # days`: `14`, where OpenAlgo got `'14'` and failed its int().
     *
     * @return array{0: string, 1: string}|null the quote, the text between the quotes
     */
    private static function quotedValue(string $raw): ?array
    {
        if (preg_match('/^\'([^\']*)\'[ \t]*(?:#.*)?$/s', rtrim($raw), $m) === 1) {
            return ["'", $m[1]];
        }
        if (preg_match('/^"((?:\\\\.|[^"\\\\])*)"[ \t]*(?:#.*)?$/s', rtrim($raw), $m) === 1) {
            return ['"', $m[1]];
        }

        return null;
    }

    /**
     * The variables of a `.env`, by name.
     *
     * @return array<string, string>
     */
    public static function variables(string $contents): array
    {
        $vars = [];
        foreach (self::parse($contents) as $row) {
            if (($row['type'] ?? '') === 'variable') {
                $vars[(string) $row['key']] = (string) ($row['value'] ?? '');
            }
        }

        return $vars;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    public static function serialise(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            switch ($row['type'] ?? null) {
                case 'variable':
                    $key = (string) ($row['key'] ?? '');
                    if ($key === '') {
                        continue 2;
                    }
                    $lines[] = $key.'='.self::quote((string) ($row['value'] ?? ''), ($row['literal'] ?? false) === true);
                    break;
                case 'comment':
                    $lines[] = (string) ($row['text'] ?? '');
                    break;
                case 'blank':
                    $lines[] = '';
                    break;
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Override existing keys (or append missing ones) with the given map.
     * Only keys present in $overrides are changed; empty override values are skipped.
     *
     * @param  array<string, string>  $overrides
     */
    public static function merge(string $baseContents, array $overrides): string
    {
        $filtered = [];
        foreach ($overrides as $key => $value) {
            if (! is_string($key) || $key === '' || ! is_string($value)) {
                continue;
            }
            $filtered[$key] = $value;
        }
        if ($filtered === []) {
            return $baseContents === '' ? '' : (str_ends_with($baseContents, "\n") ? $baseContents : $baseContents."\n");
        }

        $rows = self::parse($baseContents);
        $seen = [];
        foreach ($rows as $i => $row) {
            if (($row['type'] ?? null) !== 'variable') {
                continue;
            }
            $key = $row['key'] ?? '';
            if ($key !== '' && array_key_exists($key, $filtered)) {
                $rows[$i]['value'] = $filtered[$key];
                $rows[$i]['literal'] = true;
                $seen[$key] = true;
            }
        }
        foreach ($filtered as $key => $value) {
            if (! isset($seen[$key])) {
                $rows[] = ['type' => 'variable', 'key' => $key, 'value' => $value, 'literal' => true];
            }
        }

        return self::serialise($rows);
    }

    /**
     * Comment out the lines Docker Compose's dotenv reader refuses (keys outside letters, digits and `_ . - [ ]`).
     * Lines inside a multi-line quoted value are values to Compose, not keys.
     *
     * @return array{0: string, 1: list<int>} contents, the 1-based lines commented out
     */
    public static function withoutComposeRejectedLines(string $contents): array
    {
        $lines = explode("\n", $contents);
        $rejected = [];
        $openQuote = null;
        foreach ($lines as $i => $line) {
            if ($openQuote !== null) {
                if (preg_match('/(?<!\\\\)'.preg_quote($openQuote, '/').'/', $line) === 1) {
                    $openQuote = null;
                }

                continue;
            }
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $statement = (string) preg_replace('/^export\s+/', '', $trimmed);
            $parts = preg_split('/[=:]/', $statement, 2) ?: [$statement];
            if (preg_match('/^[\p{L}\p{N}_.\-\[\]]+$/u', rtrim($parts[0])) !== 1) {
                $lines[$i] = '# '.$line;
                $rejected[] = $i + 1;

                continue;
            }
            $value = ltrim($parts[1] ?? '');
            $quote = $value[0] ?? '';
            if (($quote === '"' || $quote === "'")
                && preg_match('/(?<!\\\\)'.preg_quote($quote, '/').'/', substr($value, 1)) !== 1) {
                $openQuote = $quote;
            }
        }

        return $rejected === [] ? [$contents, []] : [implode("\n", $lines), $rejected];
    }

    private static function unquote(string $raw): string
    {
        $quoted = self::quotedValue($raw);
        if ($quoted !== null) {
            return $quoted[0] === '"' ? self::unescaped($quoted[1]) : $quoted[1];
        }
        $value = $raw;
        $len = strlen($value);
        if ($len >= 2) {
            $first = $value[0];
            $last = $value[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);

                return $first === '"' ? self::unescaped($value) : $value;
            }
        }
        $hashPos = strpos($value, ' #');
        if ($hashPos !== false) {
            $value = substr($value, 0, $hashPos);
        }

        return rtrim($value);
    }

    private static function unescaped(string $doubleQuoted): string
    {
        return str_replace(
            ['\\n', '\\r', '\\t', '\\"', '\\\\'],
            ["\n", "\r", "\t", '"', '\\'],
            $doubleQuoted,
        );
    }

    /**
     * $literal: the value is meant as written, so a `$` must not reach Compose's interpolation.
     * One that cannot be single-quoted uses `$$`, Compose's escape inside double quotes.
     */
    private static function quote(string $value, bool $literal = false): string
    {
        if ($value === '') {
            return '';
        }
        if ($literal && str_contains($value, '$')) {
            if (preg_match("/['\n\r]/", $value) !== 1) {
                return "'".$value."'";
            }
            $escaped = str_replace(['\\', '"', "\n", "\r", "\t", '$'], ['\\\\', '\\"', '\\n', '\\r', '\\t', '$$'], $value);

            return '"'.$escaped.'"';
        }
        $needsQuoting = preg_match('/[\s"\'#\\\\]/', $value) === 1
            || $value[0] === '"' || $value[0] === "'";
        if (! $needsQuoting) {
            return $value;
        }
        $escaped = str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], $value);

        return '"'.$escaped.'"';
    }

    /**
     * Missing `.env` files that Docker Compose will refuse to start without.
     *
     * @return list<array{example: string, dest: string, relative: string}>
     */
    public static function nestedEnvExampleCopies(string $projectDir): array
    {
        return EnvExampleCopies::for($projectDir);
    }

    /**
     * @return array<string, array{example: string, dest: string, relative: string}>
     */
    public static function envLocalCopies(string $projectDir): array
    {
        return EnvExampleCopies::local($projectDir);
    }

    public static function projectMentionsEnvLocal(string $projectDir): bool
    {
        return EnvExampleCopies::mentionsEnvLocal($projectDir);
    }

    /**
     * Relative `env_file:` paths Docker Compose will look for, for a pipeline that reads the file as root.
     *
     * @return list<string>
     */
    public static function composeEnvFileRelativePathsFromYaml(string $raw): array
    {
        return ComposeEnvFiles::declaredIn($raw);
    }

    /**
     * DB_* from `.env`, falling back to `.env.example`; `$read` goes through the account's file layer for a 0600 `.env`.
     *
     * @param  (callable(string): ?string)|null  $read  path => contents, null when absent
     * @return array{connection: string, host: string, port: string, database: string, username: string, password: string}
     */
    public static function databaseSettings(string $projectDir, ?callable $read = null): array
    {
        $settings = [
            'connection' => '',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => '',
            'username' => '',
            'password' => '',
        ];
        $map = [
            'DB_CONNECTION' => 'connection',
            'DB_HOST' => 'host',
            'DB_PORT' => 'port',
            'DB_DATABASE' => 'database',
            'DB_USERNAME' => 'username',
            'DB_PASSWORD' => 'password',
        ];
        $projectDir = rtrim($projectDir, '/');
        $read ??= self::readHostFile(...);
        foreach (['.env', '.env.example'] as $name) {
            $contents = $read($projectDir.'/'.$name);
            if (! is_string($contents) || $contents === '') {
                continue;
            }
            foreach (self::parse($contents) as $row) {
                if (($row['type'] ?? '') !== 'variable') {
                    continue;
                }
                $key = $row['key'] ?? '';
                if ($key !== '' && isset($map[$key])) {
                    $settings[$map[$key]] = (string) ($row['value'] ?? '');
                }
            }
            break;
        }

        return $settings;
    }

    /** A file on the engine's own filesystem, or null when absent or unreadable. */
    public static function readHostFile(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }
        $contents = AccountHomeRead::contents($path);

        return is_string($contents) ? $contents : null;
    }
}
