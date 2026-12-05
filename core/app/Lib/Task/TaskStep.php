<?php

namespace App\Lib\Task;

/**
 * A task log line as a deploy writes it ({"ts","stage","level","msg"}, {@see TaskLogSink}), for the jobs that are not
 * deploys: a backup, a restore or a push shows its steps in the task's log the same way.
 */
final class TaskStep
{
    public static function payload(string $message, string $level = 'info', ?string $stage = null): string
    {
        return (string) json_encode([
            'ts' => time(),
            'stage' => $stage,
            'level' => $level,
            'msg' => $message,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** 1536 -> "1.5 KB": a size as a log line reads it. */
    public static function bytes(int $bytes): string
    {
        foreach (['GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return round($bytes / $size, 1).' '.$unit;
            }
        }

        return $bytes.' B';
    }
}
