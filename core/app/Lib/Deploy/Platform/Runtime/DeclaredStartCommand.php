<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\TomlTable;

/**
 * The start command a project names for a hosting platform, which says how it runs in production better than its
 * `start` script does: Railway's config as code (`railway.json`, then `railway.toml`, `[deploy] startCommand`), then
 * `nixpacks.toml` (`[start] cmd`), then a Procfile's `web:` line, the order Railway itself reads them in.
 *
 * tinykit's `start` was `node build/index.js`, its railway.toml started `deploy/railway/start.sh`, which first runs the
 * PocketBase the app keeps its data in: started from `start`, the app showed its setup page and nothing worked.
 */
final class DeclaredStartCommand
{
    public const RAILWAY_JSON = 'railway.json';

    public const RAILWAY_TOML = 'railway.toml';

    public const NIXPACKS_TOML = 'nixpacks.toml';

    public const PROCFILE = 'Procfile';

    /** Programs a start script commonly fetches or polls with, which the slim Node image has not. */
    private const PROGRAMS_MISSING_FROM_SLIM = ['curl', 'wget'];

    /** Above this a file a start command runs is not a script worth reading. */
    private const MAX_SCRIPT_BYTES = 65536;

    private function __construct(public readonly string $command, public readonly string $source) {}

    /** What the project declares, from the first file that names a command; null when none does. */
    public static function of(ProjectContext $context): ?self
    {
        if ($context->projectDir === '') {
            return null;
        }
        $readers = [
            self::RAILWAY_JSON => static fn (string $body): ?string => self::railwayJson($body),
            self::RAILWAY_TOML => static fn (string $body): ?string => self::tomlString($body, 'deploy', 'startCommand'),
            self::NIXPACKS_TOML => static fn (string $body): ?string => self::tomlString($body, 'start', 'cmd'),
            self::PROCFILE => static fn (string $body): ?string => self::procfileWeb($body),
        ];
        foreach ($readers as $file => $read) {
            $body = $context->contents($file);
            $command = $body === null ? null : $read($body);
            if ($command !== null) {
                return new self($command, $file);
            }
        }

        return null;
    }

    /**
     * Does the declared command, or a shell script it runs, call a program the slim image lacks? tinykit's start.sh
     * waits for PocketBase with `curl` and exited 1 without it.
     */
    public static function needsFullImage(ProjectContext $context): bool
    {
        $declared = self::of($context);
        if ($declared === null) {
            return false;
        }
        foreach ([$declared->command, ...self::scriptsRunBy($context, $declared->command)] as $text) {
            if (self::callsMissingProgram($text)) {
                return true;
            }
        }

        return false;
    }

    /** `deploy.startCommand` of a railway.json; a file that is not JSON names nothing. */
    private static function railwayJson(string $body): ?string
    {
        $config = json_decode($body, true);
        $command = is_array($config) && is_array($config['deploy'] ?? null) ? ($config['deploy']['startCommand'] ?? null) : null;

        return is_string($command) ? self::nonEmpty($command) : null;
    }

    /** A one-line string value of $key in $table: TOML's basic (`"…"`, escapes read as JSON's) or literal (`'…'`) form. */
    private static function tomlString(string $toml, string $table, string $key): ?string
    {
        $body = TomlTable::body($toml, $table);
        if ($body === null) {
            return null;
        }
        $pattern = '/^[ \t]*'.preg_quote($key, '/').'[ \t]*=[ \t]*(?:"((?:[^"\\\\\n]|\\\\.)*)"|\'([^\'\n]*)\')/m';
        if (preg_match($pattern, $body, $m) !== 1) {
            return null;
        }
        if (isset($m[2]) && $m[2] !== '') {
            return self::nonEmpty($m[2]);
        }
        $decoded = json_decode('"'.$m[1].'"');

        return self::nonEmpty(is_string($decoded) ? $decoded : $m[1]);
    }

    private static function procfileWeb(string $procfile): ?string
    {
        return preg_match('/^\s*web\s*:\s*(.+)$/mi', $procfile, $m) === 1 ? self::nonEmpty($m[1]) : null;
    }

    private static function nonEmpty(string $command): ?string
    {
        $command = trim($command);

        return $command === '' ? null : $command;
    }

    /**
     * The contents of the `.sh` files inside the project that $command names (`./deploy/start.sh`, `bash start.sh`).
     *
     * @return list<string>
     */
    private static function scriptsRunBy(ProjectContext $context, string $command): array
    {
        if (preg_match_all('#(?:^|[\s;&|(=])(?:\./)?((?:[\w.-]+/)*[\w.-]+\.sh)\b#', $command, $matches) < 1) {
            return [];
        }
        $scripts = [];
        foreach (array_unique($matches[1]) as $relative) {
            if (str_contains($relative, '..')) {
                continue;
            }
            $path = $context->path($relative);
            $size = is_file($path) ? filesize($path) : false;
            $body = $size !== false && $size <= self::MAX_SCRIPT_BYTES ? $context->contents($relative) : null;
            if ($body !== null) {
                $scripts[] = $body;
            }
        }

        return $scripts;
    }

    /** A program run as a command word, not a word in a comment or an echoed sentence. */
    private static function callsMissingProgram(string $text): bool
    {
        $programs = implode('|', self::PROGRAMS_MISSING_FROM_SLIM);
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || preg_match('/^(?:echo|printf)\b/', $line) === 1) {
                continue;
            }
            if (preg_match('/(?:^|[;&|(`]|\$\(|\b(?:if|then|do|while|until|!)\s)\s*(?:'.$programs.')(?:\s|$)/', $line) === 1) {
                return true;
            }
        }

        return false;
    }
}
