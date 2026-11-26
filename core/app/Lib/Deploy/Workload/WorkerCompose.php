<?php

namespace App\Lib\Deploy\Workload;

/**
 * A compose file's worker services as a worker runs: no port published, and restarted when the process exits,
 * code 0 included, unless the file names a policy of its own.
 */
final class WorkerCompose
{
    public const RESTART_POLICY = 'unless-stopped';

    /**
     * @param  array<string, mixed>  $compose
     * @param  list<string>  $workers
     * @return array<string, mixed>
     */
    public static function apply(array $compose, array $workers): array
    {
        foreach ($workers as $name) {
            $service = $compose['services'][$name] ?? null;
            if (is_array($service)) {
                $compose['services'][$name] = self::asWorker($service);
            }
        }

        return $compose;
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function asWorker(array $service): array
    {
        unset($service['ports']);
        if (in_array($service['restart'] ?? null, [null, ''], true)) {
            $service['restart'] = self::RESTART_POLICY;
        }

        return $service;
    }
}
