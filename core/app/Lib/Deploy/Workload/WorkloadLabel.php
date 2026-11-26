<?php

namespace App\Lib\Deploy\Workload;

/**
 * A compose service marked by its own `labels:`, `panelalpha.workload: worker` in the map form or
 * `panelalpha.workload=worker` in the list form, as a service of the app config's `services:` is.
 */
final class WorkloadLabel
{
    public const NAME = 'panelalpha.workload';

    /**
     * Each service of $compose its label marks, with the workload it names.
     *
     * @param  array<string, mixed>  $compose
     * @return array<string, string>
     */
    public static function services(array $compose): array
    {
        $marked = [];
        foreach (is_array($compose['services'] ?? null) ? $compose['services'] : [] as $name => $service) {
            $workload = is_array($service) ? self::of($service['labels'] ?? null) : null;
            if ($workload !== null) {
                $marked[(string) $name] = $workload;
            }
        }

        return $marked;
    }

    private static function of(mixed $labels): ?string
    {
        if (! is_array($labels)) {
            return null;
        }
        $value = array_is_list($labels) ? self::listed($labels) : ($labels[self::NAME] ?? null);
        $value = is_string($value) ? strtolower(trim($value)) : null;

        return Workload::isValid($value) ? $value : null;
    }

    /** @param  list<mixed>  $labels */
    private static function listed(array $labels): ?string
    {
        foreach ($labels as $label) {
            if (is_string($label) && str_starts_with(trim($label), self::NAME.'=')) {
                return substr(trim($label), strlen(self::NAME) + 1);
            }
        }

        return null;
    }
}
