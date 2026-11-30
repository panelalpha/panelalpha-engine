<?php

namespace App\Lib\Usage;

use App\Integrations\Statistics\Statistics;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * This calendar month's transfer and visitors of every project, read from the
 * statistics in the background and stored, so listing projects never reads them.
 */
class ProjectTraffic
{
    public function __construct(private Statistics $statistics) {}

    /** @return int projects measured */
    public function sample(): int
    {
        $now = Carbon::now();
        $rows = [];
        foreach ($this->domainsByProject() as $username => $domains) {
            $bytes = $this->monthBytes($username, $domains);
            if ($bytes !== null) {
                $visitors = $this->monthVisitors($username, $domains);
                $rows[] = [
                    'username' => $username,
                    'month' => $now->format('Y-m'),
                    'used_bytes' => $bytes,
                    'unique_visitors' => $visitors['unique'] ?? null,
                    'visits' => $visitors['visits'] ?? null,
                    'traffic_measured_at' => $now->copy()->utc()->format('Y-m-d H:i:s'),
                ];
            }
        }

        DB::transaction(function () use ($rows): void {
            StoredProjectUsage::write($rows, ['month', 'used_bytes', 'unique_visitors', 'visits', 'traffic_measured_at']);
            StoredProjectUsage::forgetDeletedProjects();
        });

        return count($rows);
    }

    /**
     * Every stored measurement; empty before the first one or while the table is not migrated.
     *
     * @return array<string, array{month: string, used_bytes: int, unique: ?int, visits: ?int, measured_at: string}> username => measurement
     */
    public static function all(): array
    {
        return array_filter(array_map(self::fromRow(...), StoredProjectUsage::all()));
    }

    /**
     * The transfer and visitors part of a stored usage row; null when there is no row or its transfer was never measured.
     *
     * @return ?array{month: string, used_bytes: int, unique: ?int, visits: ?int, measured_at: string}
     */
    public static function fromRow(?object $row): ?array
    {
        if ($row === null || $row->traffic_measured_at === null) {
            return null;
        }

        return [
            'month' => (string) $row->month,
            'used_bytes' => (int) $row->used_bytes,
            'unique' => $row->unique_visitors === null ? null : (int) $row->unique_visitors,
            'visits' => $row->visits === null ? null : (int) $row->visits,
            'measured_at' => Carbon::parse((string) $row->traffic_measured_at, 'UTC')->toIso8601ZuluString(),
        ];
    }

    /** @param list<string> $domains */
    private function monthBytes(string $username, array $domains): ?int
    {
        try {
            return $this->statistics->projectCalendarMonthBytes($domains);
        } catch (\Throwable $e) {
            Log::warning("Could not read this month's transfer of {$username}: ".$e->getMessage());

            return null;
        }
    }

    /**
     * @param  list<string>  $domains
     * @return ?array{unique: int, visits: int}
     */
    private function monthVisitors(string $username, array $domains): ?array
    {
        try {
            return $this->statistics->projectCalendarMonthVisitors($domains);
        } catch (\Throwable $e) {
            Log::warning("Could not read this month's visitors of {$username}: ".$e->getMessage());

            return null;
        }
    }

    /** @return array<string, list<string>> username => domain names */
    private function domainsByProject(): array
    {
        $domains = [];
        foreach (User::query()->pluck('username', 'id') as $id => $username) {
            $domains[(int) $id] = ['username' => (string) $username, 'names' => []];
        }
        foreach (Domain::query()->get(['user_id', 'domain']) as $domain) {
            if (isset($domains[(int) $domain->user_id])) {
                $domains[(int) $domain->user_id]['names'][] = (string) $domain->domain;
            }
        }

        return array_column($domains, 'names', 'username');
    }
}
