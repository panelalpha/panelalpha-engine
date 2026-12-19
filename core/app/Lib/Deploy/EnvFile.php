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
     * A quoted value may run over several lines, as Compose's dotenv reads it.
     *
     * @return array<int, array<string, string|true>>
     */
    public static function parse(string $contents): array
    {
        $rows = [];
        $lines = preg_split("/\r\n|\n|\r/", $contents) ?: [];
        $lastIndex = count($lines) - 1;
        for ($index = 0; $index <= $lastIndex; $index++) {
            $line = $lines[$index];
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
            $closing = self::closingLineOfQuotedValue($lines, $index);
            $row = self::variableRow($closing === null ? $line : implode("\n", array_slice($lines, $index, $closing - $index + 1)));
            if ($row !== null) {
                $rows[] = $row;
                $index = $closing ?? $index;

                continue;
            }
            $rows[] = ['type' => 'comment', 'text' => $line];
        }

        return $rows;
    }

    /**
     * The index of the line that closes a quoted value opened on line $index and left open there; null when the
     * value closes on its own line, or never does, which Compose refuses and so is read line by line as before.
     *
     * @param  list<string>  $lines
     */
    private static function closingLineOfQuotedValue(array $lines, int $index): ?int
    {
        if (preg_match('/^\s*(?:export\s+)?[A-Za-z_][A-Za-z0-9_]*\s*=[ \t]*([\'"])(.*)$/s', $lines[$index], $m) !== 1
            || self::closesQuote($m[2], $m[1])) {
            return null;
        }
        $text = $m[2];
        for ($next = $index + 1; $next < count($lines); $next++) {
            $text .= "\n".$lines[$next];
            if (self::closesQuote($text, $m[1])) {
                return $next;
            }
        }

        return null;
    }

    /** Whether $text, the part of a value after its opening quote, holds the closing one. */
    private static function closesQuote(string $text, string $quote): bool
    {
        return $quote === "'"
            ? str_contains($text, "'")
            : preg_match('/^(?:\\\\.|[^"\\\\])*"/s', $text) === 1;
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
        if (preg_match('/^\s*export\s/', $line) === 1) {
            $row['export'] = true;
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
     * dotenv reads `LOG_RETENTION='14'   # days`: `14`, not `'14'`.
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
     * @param  array<int, array<string, string|true>>  $rows
     * @param  string  $eol  the line end of the file the rows came from ({@see lineEnding()})
     */
    public static function serialise(array $rows, string $eol = "\n"): string
    {
        $lines = [];
        foreach ($rows as $row) {
            switch ($row['type'] ?? null) {
                case 'variable':
                    $key = (string) ($row['key'] ?? '');
                    if ($key === '') {
                        continue 2;
                    }
                    $lines[] = (($row['export'] ?? false) === true ? 'export ' : '')
                        .$key.'='.self::quote((string) ($row['value'] ?? ''), ($row['literal'] ?? false) === true);
                    break;
                case 'comment':
                    $lines[] = (string) ($row['text'] ?? '');
                    break;
                case 'blank':
                    $lines[] = '';
                    break;
            }
        }

        return $lines === [] ? '' : implode($eol, $lines).$eol;
    }

    /** `\r\n` when $contents ends its first line so, a file written on Windows; `\n` otherwise. */
    public static function lineEnding(string $contents): string
    {
        $end = strpos($contents, "\n");

        return $end !== false && $end > 0 && $contents[$end - 1] === "\r" ? "\r\n" : "\n";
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

        return self::serialise($rows, self::lineEnding($baseContents));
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
            if (preg_match("/['\r]/", $value) !== 1) {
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
