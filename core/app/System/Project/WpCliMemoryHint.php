<?php

namespace App\System\Project;

use App\System;
use App\System\Privileged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Exit code 137 is a SIGKILL, and WP-CLI prints at most "Killed". After one, the account's container (where the project's
 * memory limit sits, for PHP hosting and container projects alike) says whether it was out of memory: a new `oom_kill` in
 * its cgroup's `memory.events` is a kill by an OOM killer, a new `oom` with it the container reaching its limit, a kill
 * without one the server running out. Counters live as long as the container, so the last values seen are kept per
 * container start, and an old kill is not reported again. Best effort: a read that fails leaves the result as it was.
 */
final class WpCliMemoryHint
{
    public const EXIT_CODE = 137;

    /** Each source under its own label, so a file the host's cgroup version lacks only leaves its section empty. */
    public const SCRIPT = 'd=/sys/fs/cgroup; '
        .'echo "[id]"; cat /proc/sys/kernel/random/boot_id 2>/dev/null; sed "s/.*) //" /proc/1/stat 2>/dev/null | cut -d" " -f20; '
        .'for n in memory.events memory.max memory.peak; do echo "[v2 $n]"; cat "$d/$n" 2>/dev/null; done; '
        .'for n in memory.oom_control memory.limit_in_bytes memory.max_usage_in_bytes; do echo "[v1 $n]"; cat "$d/memory/$n" 2>/dev/null; done; '
        .'true';

    private const CACHE_PREFIX = 'wp-cli-oom:';

    /** cgroup v1 writes "no limit" as a number near 2^63. */
    private const NO_LIMIT_FROM = 1 << 60;

    /**
     * $result with a line on the container's memory appended to its stderr when it is an exit 137.
     *
     * @template T of array{exit_code: int, stdout: string, stderr: string}
     *
     * @param  T  $result
     * @return T
     */
    public static function appendTo(array $result, System $system, string $username): array
    {
        if ($result['exit_code'] !== self::EXIT_CODE) {
            return $result;
        }
        $hint = self::hint($system, $username);
        if ($hint === null) {
            return $result;
        }
        $stderr = rtrim($result['stderr'], "\n");
        $result['stderr'] = ($stderr === '' ? '' : $stderr."\n").$hint."\n";

        return $result;
    }

    private static function hint(System $system, string $username): ?string
    {
        try {
            $process = $system->runProcess(Privileged::accountContainer($username)->exec(['sh', '-c', self::SCRIPT]));
            $output = $process->getOutput();
            if (trim($output) === '') {
                throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'the memory read printed nothing');
            }
            $stats = self::parse($output);
            [$newKill, $newOom] = self::sinceLastSeen($username, $stats);
            $hint = self::describe($newKill, $newOom, $stats['limit_mb'], $stats['peak_mb']);
            self::log('info', 'WP-CLI exited with code 137', ['account' => $username, 'new_oom_kill' => $newKill, 'new_oom' => $newOom] + $stats);

            return $hint;
        } catch (\Throwable $e) {
            self::log('warning', 'Could not read the project container\'s memory after WP-CLI exit code 137', ['account' => $username, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Whether `oom_kill` and `oom` grew since this container was last read; null where the counter is not there. A kill
     * counts as new when the last values cannot be kept.
     *
     * @param  array{id: string, oom_kill: ?int, oom: ?int, limit_mb: ?int, peak_mb: ?int}  $stats
     * @return array{0: ?bool, 1: ?bool}
     */
    private static function sinceLastSeen(string $username, array $stats): array
    {
        if ($stats['oom_kill'] === null) {
            return [null, null];
        }
        $key = self::CACHE_PREFIX.$username.':'.sha1($stats['id']);
        try {
            $last = Cache::get($key);
            Cache::forever($key, ['oom_kill' => $stats['oom_kill'], 'oom' => $stats['oom']]);
        } catch (\Throwable $e) {
            self::log('warning', 'Could not keep the WP-CLI out-of-memory counters', ['account' => $username, 'error' => $e->getMessage()]);
            $last = null;
        }
        $last = is_array($last) ? $last : [];

        $newKill = $stats['oom_kill'] > (int) ($last['oom_kill'] ?? 0);
        $newOom = $stats['oom'] === null ? null : $stats['oom'] > (int) ($last['oom'] ?? 0);

        return [$newKill, $newOom];
    }

    /**
     * The cgroup v2 values, or the v1 ones where v2 has none; v1 has no count of the limit being reached (`oom`).
     *
     * @return array{id: string, oom_kill: ?int, oom: ?int, limit_mb: ?int, peak_mb: ?int}
     */
    public static function parse(string $output): array
    {
        $sections = [];
        $current = null;
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^\[(id|v[12] [a-z_.]+)\]$/', $line, $match) === 1) {
                $current = $match[1];
                $sections[$current] = '';
            } elseif ($current !== null && $line !== '') {
                $sections[$current] .= $line."\n";
            }
        }

        $counter = static function (string $name) use ($sections): ?int {
            foreach (['v2 memory.events', 'v1 memory.oom_control'] as $section) {
                if (preg_match('/^'.$name.' (\d+)$/m', $sections[$section] ?? '', $match) === 1) {
                    return (int) $match[1];
                }
            }

            return null;
        };

        return [
            'id' => trim($sections['id'] ?? ''),
            'oom_kill' => $counter('oom_kill'),
            'oom' => preg_match('/^oom (\d+)$/m', $sections['v2 memory.events'] ?? '', $match) === 1 ? (int) $match[1] : null,
            'limit_mb' => self::megabytes($sections['v2 memory.max'] ?? null) ?? self::megabytes($sections['v1 memory.limit_in_bytes'] ?? null),
            'peak_mb' => self::megabytes($sections['v2 memory.peak'] ?? null) ?? self::megabytes($sections['v1 memory.max_usage_in_bytes'] ?? null),
        ];
    }

    private static function megabytes(?string $bytes): ?int
    {
        $bytes = trim((string) $bytes);
        if (! ctype_digit($bytes) || (int) $bytes >= self::NO_LIMIT_FROM) {
            return null;
        }

        return intdiv((int) $bytes, 1048576);
    }

    /**
     * One line for the admin. Without the `oom` count (cgroup v1), a peak that reached the limit counts as the limit. A
     * peak above the limit is from before the limit was lowered, and is left out.
     */
    public static function describe(?bool $newKill, ?bool $newOom, ?int $limitMb, ?int $peakMb): string
    {
        $limit = $limitMb === null ? 'no memory limit' : "a memory limit of {$limitMb} MB";
        $peak = $peakMb === null || ($limitMb !== null && $peakMb > $limitMb) ? '' : ", peak {$peakMb} MB";
        $state = "(the project container has {$limit}{$peak})";
        $killed = 'WP-CLI was killed (exit code 137)';

        if ($newKill === null) {
            return "{$killed}, most likely for lack of memory {$state}.";
        }
        if (! $newKill) {
            return "{$killed}, but the project container recorded no out-of-memory kill {$state}: something else stopped it.";
        }
        $reachedLimit = $newOom ?? ($limitMb !== null && $peakMb !== null && $peakMb >= $limitMb);
        if ($reachedLimit) {
            return $limitMb === null
                ? "{$killed}: a container inside the project reached its own memory limit {$state}."
                : "{$killed}: the project ran out of its memory limit {$state}. Raise the project's memory limit, or make the command use less memory.";
        }

        return "{$killed}: the server ran out of memory, and the kernel killed it while the project was below its own limit {$state}.";
    }

    /**
     * Best effort, as there is no logger outside the application.
     *
     * @param  array<string, mixed>  $context
     */
    private static function log(string $level, string $message, array $context): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (\Throwable) {
        }
    }
}
