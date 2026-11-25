<?php

namespace App\Lib\Deploy\Platform;

/**
 * One TOML table out of a hand-written manifest (pyproject.toml, Cargo.toml) without a parser dependency: its header
 * indented or not, a `# comment` allowed after it, and its body up to the next header.
 */
final class TomlTable
{
    /** Exactly this table, not one whose name merely starts with it (`[project.scripts]` is not `[project]`). */
    public static function has(string $toml, string $table): bool
    {
        return preg_match('/'.self::header($table).'/m', $toml) === 1;
    }

    /** The lines of $table, up to the next table header; null when the document has no such table. */
    public static function body(string $toml, string $table): ?string
    {
        $pattern = '/'.self::header($table).'(.*?)(?=^[ \t]*\[|\z)/ms';

        return preg_match($pattern, $toml, $matches) === 1 ? $matches[1] : null;
    }

    private static function header(string $table): string
    {
        return '^[ \t]*\['.preg_quote($table, '/').'\][ \t]*(?:#[^\n]*)?\r?$';
    }
}
