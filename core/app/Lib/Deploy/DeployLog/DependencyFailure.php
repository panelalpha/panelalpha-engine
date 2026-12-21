<?php

namespace App\Lib\Deploy\DeployLog;

/**
 * Names the containers `docker compose up` gave up on as dependencies and picks the line of their output that
 * says why, which compose itself never reports.
 */
final class DependencyFailure
{
    /** Marks the lines this class writes; the explainer rule keys on it. */
    public const PREFIX = 'error: service ';

    /** Compose's `is unhealthy`: the container is up and its own health check is what compose gave up on. */
    public const UNHEALTHY = 'unhealthy';

    /**
     * How a dependency that is still running is named, instead of "did not start": compose abandoned its health
     * check, not the container, so what it printed says nothing about why the deploy stopped.
     */
    public const RUNNING = 'started, but the health check its image or compose file defines never passed';

    /**
     * How a dependency the kernel killed for its memory is named. Compose waits on the health check of a container that
     * is dead or restarting and calls it unhealthy, which would read as a health check that timed out.
     */
    public const OUT_OF_MEMORY = 'was killed by the kernel for running out of memory';

    /** How much of a container's own output to quote. */
    private const CAUSE_LINES = 6;

    /** How far back in a container's output to look. */
    private const WINDOW = 40;

    /**
     * A line that says what went wrong, in the forms datastores and runtimes
     * print it: `Error: …`, `FATAL:  …`, `[ERROR] [MY-010119] …`, `panic: …`.
     */
    private const CAUSE = '/(?:^|\s|\[)(?:error|fatal|panic|exception|traceback|critical|emerg)\b[:\]\s]/i';

    /**
     * A JSON log record at error level or above: pino and bunyan write `"level":50` (error) or `60` (fatal), other
     * loggers a named level, and MongoDB 4.4+ a one-letter severity ahead of its component (`"s":"F",  "c":"CONTROL"`).
     */
    private const ERROR_RECORD = '/"level"\s*:\s*(?:[5-9]\d\b|"(?:error|fatal)")|'.self::MONGODB_ERROR_RECORD.'/i';

    /** MongoDB's structured log at error (`E`) or fatal (`F`) severity. */
    private const MONGODB_ERROR_RECORD = '"s"\s*:\s*"[EF]"\s*,\s*"c"\s*:';

    /** C0 control characters other than whitespace: `mysqladmin` rings the terminal bell (BEL) ahead of its error. */
    private const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /**
     * A line that says what went wrong without the word "error": a runtime's own exception name (`RuntimeError:`,
     * `ImproperlyConfigured:`), or a traceback frame, whose indented `raise` line is where the reason is.
     */
    private const EXCEPTION = '/(?:^|[\s\[])\.?[A-Za-z_][\w.]*(?:Error|Exception|Failure):\s'
        .'|^\s*File "[^"]+", line \d+|^\s*raise\s|^Traceback \(most recent call last\)/m';

    /**
     * The containers or services compose gave up on, with what it said about
     * them, in the order it said it.
     *
     * @return list<array{kind: 'container'|'service', name: string, state: string}>
     */
    public static function failed(string $composeOutput): array
    {
        $found = [];
        if (preg_match_all('/dependency failed to start: container (\S+) (is unhealthy|exited \(\d+\))/', $composeOutput, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $found[$match[1]] = ['kind' => 'container', 'name' => $match[1], 'state' => self::state($match[2])];
            }
        }
        if (preg_match_all('/service "([^"]+)" didn.?t complete successfully:? (exit(?: code)? \d+)/', $composeOutput, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $found[$match[1]] ??= ['kind' => 'service', 'name' => $match[1], 'state' => self::state($match[2])];
            }
        }

        return array_values($found);
    }

    /** `is unhealthy` -> `unhealthy`, `exited (1)` / `exit code 1` -> `exited with code 1`. */
    private static function state(string $said): string
    {
        return preg_match('/(\d+)/', $said, $m) === 1 ? "exited with code {$m[1]}" : self::UNHEALTHY;
    }

    /**
     * The part of a container's output that says why: from the first error line in its last WINDOW lines, else
     * the last few lines, without compose's `name  | ` prefix and docker's timestamps.
     *
     * `$fallback` is off for a container that is still running: its last lines are startup notes (a banner, a
     * web server's `ServerName` warning), and quoting them names the dependency without saying anything about
     * it. Then only output that really names an error is quoted, and none when it names none.
     */
    public static function cause(string $logs, bool $fallback = true): string
    {
        $lines = [];
        foreach (preg_split('/\R/', $logs) ?: [] as $line) {
            $line = (string) preg_replace('/^[\w.-]+\s+\|\s?/', '', $line);
            $line = (string) preg_replace('/^\d{4}-\d{2}-\d{2}T[\d:.]+Z\s/', '', $line);
            if (trim($line) !== '') {
                $lines[] = rtrim($line);
            }
        }
        $window = array_slice($lines, -self::WINDOW);
        foreach ($window as $i => $line) {
            if (preg_match(self::CAUSE, $line) === 1 || preg_match(self::EXCEPTION, $line) === 1) {
                return implode("\n", array_slice($window, $i, self::CAUSE_LINES));
            }
        }

        $record = self::lastErrorRecord($window);
        if ($record !== null) {
            return $record;
        }

        return $fallback ? implode("\n", array_slice($window, -self::CAUSE_LINES)) : '';
    }

    /**
     * The newest JSON log record that carries an error. Such a logger puts the level and the message in fields, so the
     * plain-text pattern never sees the word, and its last lines are the startup notes printed before the failure.
     *
     * @param  list<string>  $window
     */
    private static function lastErrorRecord(array $window): ?string
    {
        foreach (array_reverse($window) as $line) {
            if (preg_match(self::ERROR_RECORD, $line) === 1) {
                return self::mongodbMessage($line) ?? $line;
            }
        }

        return null;
    }

    /**
     * A MongoDB record's own message and attributes, without the timestamp, severity and ids ahead of them: its
     * fatal line (`MongoDB cannot start: Linux kernel versions 6.19.0 through 7.0.13 …`) starts past the first hundred
     * characters, and the date in front would make every failure's signature unique.
     */
    private static function mongodbMessage(string $line): ?string
    {
        if (preg_match('/'.self::MONGODB_ERROR_RECORD.'/', $line) !== 1) {
            return null;
        }
        $record = json_decode($line, true);
        if (! is_array($record) || ! is_string($record['msg'] ?? null) || trim($record['msg']) === '') {
            return null;
        }
        $attr = $record['attr'] ?? null;
        $attr = is_array($attr) && $attr !== [] ? json_encode($attr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : false;

        return trim($record['msg']).(is_string($attr) ? ' '.$attr : '');
    }

    /**
     * What the newest failing health probe printed, from a container's `State.Health`, which often gives the
     * reason the service's own output lacks; empty when no probe failed.
     *
     * @param  array<string, mixed>|null  $health
     */
    public static function probe(?array $health): string
    {
        $log = is_array($health['Log'] ?? null) ? $health['Log'] : [];
        foreach (array_reverse($log) as $entry) {
            $output = is_array($entry) ? self::withoutProgressMeter((string) ($entry['Output'] ?? '')) : '';
            if (($entry['ExitCode'] ?? 0) !== 0 && $output !== '') {
                return implode("\n", array_slice(preg_split('/\R/', $output) ?: [], 0, self::CAUSE_LINES));
            }
        }

        return '';
    }

    /**
     * A probe written as a bare `curl` prints its progress meter before it says what failed: a header and rows
     * of counters and clock fields that push `curl: (7) …` out of the few lines the sentence keeps. The meter is
     * taken out wherever it sits, so a probe whose meter and reason share one line keeps the reason.
     */
    private static function withoutProgressMeter(string $output): string
    {
        $field = '(?:\d+%?|--:--:--|\d+:\d+:\d+)';
        $output = (string) preg_replace(
            '/%\s*Total\s+% Received\s+% Xferd\s+Average\s+Speed(?:\s+Time)+\s+Current\s+Dload\s+Upload\s+Total\s+Spent\s+Left\s+Speed/',
            '',
            $output
        );
        $output = (string) preg_replace('/(?:'.$field.'\s+)+--:--:--(?:\s+'.$field.')+/', ' ', $output);

        $lines = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (trim($line) !== '') {
                $lines[] = trim((string) preg_replace('/\s{2,}/', ' ', $line));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The container's memory limit in MB, 0 when it has none, when its `docker inspect` says the kernel killed it for
     * memory; null when it did not, or could not be read.
     *
     * @param  array<string, mixed>|null  $inspect
     */
    public static function memoryKill(?array $inspect): ?int
    {
        $state = is_array($inspect['State'] ?? null) ? $inspect['State'] : [];
        if (($state['OOMKilled'] ?? false) !== true) {
            return null;
        }
        $host = is_array($inspect['HostConfig'] ?? null) ? $inspect['HostConfig'] : [];

        return intdiv(max(0, (int) ($host['Memory'] ?? 0)), 1024 * 1024);
    }

    /**
     * The line leading the failure output for one failed dependency: its name and state, what its health
     * check said, then what it printed, folded onto one line. One the kernel killed for memory is named for that
     * instead, with its limit: its health check said only that it never answered.
     */
    public static function describe(string $name, string $state, string $cause, string $probe = '', ?int $memoryLimitMb = null): string
    {
        $cause = self::oneLine($cause);
        if ($memoryLimitMb !== null) {
            $head = self::PREFIX."{$name} ".self::OUT_OF_MEMORY.($memoryLimitMb > 0 ? " (limit {$memoryLimitMb} MB)" : '');

            return $cause === '' ? $head : $head.': '.$cause;
        }
        $probe = str_replace(']', ')', self::oneLine($probe));
        $head = $state === self::UNHEALTHY
            ? self::PREFIX."{$name} ".self::RUNNING
            : self::PREFIX."{$name} did not start ({$state})";
        if ($probe !== '') {
            $head .= " [health check: {$probe}]";
        }

        return $cause === '' ? $head : $head.': '.$cause;
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace(self::CONTROL_CHARACTERS, '', $text)));
    }
}
