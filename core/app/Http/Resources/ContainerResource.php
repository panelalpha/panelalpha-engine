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
     * @return array{name: string, service: string, status: string, status_text: string, health: ?string, image: string, created_at: ?string, exit_code: int}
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
            'exit_code' => (int) ($row['ExitCode'] ?? 0),
        ];
    }

    private static function createdAt(string $printed): ?string
    {
        $created = \DateTimeImmutable::createFromFormat('!'.self::COMPOSE_CREATED_AT, substr($printed, 0, 19), new \DateTimeZone('UTC'));

        return $created === false ? null : $created->format('Y-m-d\\TH:i:s\\Z');
    }
}
