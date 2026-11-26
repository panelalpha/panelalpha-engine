<?php

namespace App\Lib\Deploy\Workload;

use App\Lib\Deploy\Platform\ManifestException;

/**
 * `workload:` and `services.<name>.workload:` of an app config: the whole project as a worker, or single compose
 * services of a web project.
 */
final class AppWorkload
{
    public const KEY = 'workload';

    public const SERVICES_KEY = 'services';

    public const KEYS = [self::KEY, self::SERVICES_KEY];

    private const SERVICE_KEYS = [self::KEY];

    /** @param  array<string, string>  $services  service name => its workload */
    private function __construct(
        public readonly ?string $workload,
        public readonly array $services,
    ) {}

    /**
     * Null when the file has neither key.
     *
     * @param  array<string, mixed>  $raw
     *
     * @throws ManifestException
     */
    public static function read(array $raw, string $subject): ?self
    {
        if (! array_key_exists(self::KEY, $raw) && ! array_key_exists(self::SERVICES_KEY, $raw)) {
            return null;
        }

        return new self(self::workload($raw[self::KEY] ?? null, $subject.": '".self::KEY."'"), self::services($raw, $subject));
    }

    /** @return list<string> */
    public function workerServices(): array
    {
        return array_keys(array_filter($this->services, static fn (string $workload): bool => $workload === Workload::WORKER));
    }

    private static function workload(mixed $value, string $where): ?string
    {
        if ($value !== null && ! Workload::isValid($value)) {
            throw new ManifestException($where.' must be one of '.implode(', ', Workload::VALUES));
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    private static function services(array $raw, string $subject): array
    {
        $declared = $raw[self::SERVICES_KEY] ?? [];
        if (! is_array($declared) || ($declared !== [] && array_is_list($declared))) {
            throw new ManifestException($subject.": '".self::SERVICES_KEY."' must map each compose service to {workload: worker|web}");
        }

        $services = [];
        foreach ($declared as $name => $entry) {
            $where = $subject.': '.self::SERVICES_KEY.'.'.$name;
            if (! is_array($entry) || array_diff(array_keys($entry), self::SERVICE_KEYS) !== []) {
                throw new ManifestException($where.' must be {workload: worker|web}');
            }
            $services[(string) $name] = self::workload($entry[self::KEY] ?? null, $where.'.'.self::KEY) ?? Workload::WEB;
        }

        return $services;
    }
}
