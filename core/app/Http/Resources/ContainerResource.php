<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/** One container of a project's stack, from the row `docker compose ps --format json` prints for it. */
class ContainerResource extends JsonResource
{
    /** How compose prints a container's creation time. */
    private const COMPOSE_CREATED_AT = 'Y-m-d H:i:s';

    /**
     * @param  mixed  $request
     * @return array{name: string, service: string, status: string, status_text: string, health: ?string, image: string, created_at: ?string, exit_code: int, ports: list<array{target_port: int, published_port: int, protocol: string, host_ip: ?string}>}
     */
    public function toArray($request): array
    {
        $row = $this->resource;
        assert(is_array($row));
        $health = (string) ($row['Health'] ?? '');

        return [
            'name' => (string) ($row['Name'] ?? ''),
            'service' => (string) ($row['Service'] ?? ''),
            'status' => (string) ($row['State'] ?? ''),
            'status_text' => (string) ($row['Status'] ?? ''),
            'health' => $health === '' ? null : $health,
            'image' => (string) ($row['Image'] ?? ''),
            'created_at' => self::createdAt((string) ($row['CreatedAt'] ?? '')),
            'exit_code' => self::exitCode($row),
            'ports' => self::ports($row['Publishers'] ?? null),
        ];
    }

    /**
     * Compose prints 0 or no ExitCode for a restarting container, and a crash loop read as a clean exit beside a status
     * text of "Restarting (1)": that text carries its last exit, so it is read from there.
     *
     * @param  array<string, mixed>  $row
     */
    private static function exitCode(array $row): int
    {
        $code = (int) ($row['ExitCode'] ?? 0);
        if ($code !== 0 || ! in_array($row['State'] ?? null, ['restarting', 'exited', 'dead'], true)) {
            return $code;
        }

        return preg_match('/^\w+\s+\((\d+)\)/', (string) ($row['Status'] ?? ''), $match) === 1 ? (int) $match[1] : $code;
    }

    /** @return list<array{target_port: int, published_port: int, protocol: string, host_ip: ?string}> */
    private static function ports(mixed $publishers): array
    {
        $ports = [];
        foreach (is_array($publishers) ? $publishers : [] as $publisher) {
            $address = (string) ($publisher['URL'] ?? '');
            $ports[] = [
                'target_port' => (int) ($publisher['TargetPort'] ?? 0),
                'published_port' => (int) ($publisher['PublishedPort'] ?? 0),
                'protocol' => (string) ($publisher['Protocol'] ?? 'tcp'),
                'host_ip' => $address === '' ? null : $address,
            ];
        }

        return $ports;
    }

    private static function createdAt(string $printed): ?string
    {
        $created = \DateTimeImmutable::createFromFormat('!'.self::COMPOSE_CREATED_AT, substr($printed, 0, 19), new \DateTimeZone('UTC'));

        return $created === false ? null : $created->format('Y-m-d\\TH:i:s\\Z');
    }
}
