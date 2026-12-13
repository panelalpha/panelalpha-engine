<?php

namespace App\Lib\Host;

use App\Models\User;
use App\System;
use App\System\Privileged;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CPU and memory of every project's DinD container and of each container inside it, read from the host's
 * cgroup files in one shell run (nothing executed inside an account), and read back for the API. Both are stored in
 * one table per resolution; a project's own row has container_id ''. A project's own hourly row also holds the last
 * disk walk of that hour ({@see ProjectDisk}); the rollup and the walk each write only their own columns.
 */
class ProjectStats
{
    private const MINUTES = 'project_metrics';

    private const HOURS = 'project_metrics_hourly';

    /** container_id of a project's own row. */
    public const WHOLE_PROJECT = '';

    /** A project sample older than this is not "now". */
    public const STALE_SECONDS = 300;

    private const DISK_COLUMNS = ['files_bytes', 'docker_bytes'];

    private const ROLLUP_COLUMNS = ['name', 'service', 'cpu_percent', 'memory_bytes', 'memory_limit_bytes', 'samples'];

    /** A host run is cut off well before the next minute's sample starts. */
    public const HOST_TIMEOUT_SECONDS = 45;

    /** @var callable(list<string>): string */
    private $runOnHost;

    /** @param (callable(list<string>): string)|null $runOnHost runs a host argv, returns stdout */
    public function __construct(?callable $runOnHost = null)
    {
        $this->runOnHost = $runOnHost ?? fn (array $argv): string => (new System)->exec($argv, [], self::HOST_TIMEOUT_SECONDS + 15);
    }

    /** @return array{projects: int, containers: int} rows written */
    public function sample(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now('UTC'))->copy()->setTimezone('UTC');
        $usernames = User::query()->pluck('username')->filter(fn ($u) => is_string($u) && $u !== '')->values()->all();
        if ($usernames === []) {
            return ['projects' => 0, 'containers' => 0];
        }

        $at = $now->format('Y-m-d H:i:s');
        try {
            $read = self::parse(($this->runOnHost)(Privileged::host()->projectStats($usernames, self::HOST_TIMEOUT_SECONDS)));
        } catch (\Throwable $e) {
            Log::warning('Could not read project stats: '.$e->getMessage());
            self::recordRun($at, false);

            return ['projects' => 0, 'containers' => 0];
        }

        $previous = $this->previous($now);

        $projects = self::projectRows($read['projects'], $previous['projects'], $at, $now);
        $containers = self::containerRows($read['containers'], $previous['containers'], $at, $now);

        self::insertChunks([...$projects, ...$containers]);
        self::recordRun($at, $read['listed']);

        return ['projects' => count($projects), 'containers' => count($containers)];
    }

    /**
     * @param  array<string, array{memory: ?int, limit: ?int, usec: ?int}>  $read
     * @param  array<string, array{usec: int, at: Carbon}>  $previous
     * @return list<array<string, mixed>>
     */
    private static function projectRows(array $read, array $previous, string $at, Carbon $now): array
    {
        $projects = [];
        foreach ($read as $username => $p) {
            $projects[] = [
                'timestamp' => $at,
                'username' => $username,
                'container_id' => self::WHOLE_PROJECT,
                'name' => null,
                'service' => null,
                'cpu_percent' => self::cpuPercent($previous[$username] ?? null, $p['usec'], $now),
                'memory_bytes' => $p['memory'],
                'memory_limit_bytes' => $p['limit'],
                'cpu_usage_usec' => $p['usec'],
            ];
        }

        return $projects;
    }

    /**
     * @param  list<array{username: string, id: string, name: ?string, service: ?string, memory: ?int, limit: ?int, usec: ?int}>  $read
     * @param  array<string, array{usec: int, at: Carbon}>  $previous
     * @return list<array<string, mixed>>
     */
    private static function containerRows(array $read, array $previous, string $at, Carbon $now): array
    {
        $containers = [];
        foreach ($read as $c) {
            $containers[] = [
                'timestamp' => $at,
                'username' => $c['username'],
                'container_id' => $c['id'],
                'name' => $c['name'],
                'service' => $c['service'],
                'cpu_percent' => self::cpuPercent($previous[$c['id']] ?? null, $c['usec'], $now),
                'memory_bytes' => $c['memory'],
                'memory_limit_bytes' => $c['limit'],
                'cpu_usage_usec' => $c['usec'],
            ];
        }

        return $containers;
    }

    private static function recordRun(string $at, bool $listed): void
    {
        DB::table('project_sample_runs')->upsert([['timestamp' => $at, 'listed' => $listed]], ['timestamp'], ['listed']);
    }

    /**
     * When the newest recent sample saw every running container: a project with no row from then on is not running.
     * Null when no recent sample did, so nothing is known.
     */
    public static function listedAt(?Carbon $now = null): ?Carbon
    {
        $since = ($now ?? Carbon::now('UTC'))->copy()->setTimezone('UTC')->subSeconds(self::STALE_SECONDS)->format('Y-m-d H:i:s');
        try {
            $at = DB::table('project_sample_runs')->where('listed', true)->where('timestamp', '>=', $since)->max('timestamp');
        } catch (QueryException) {
            return null;
        }

        return is_string($at) ? Carbon::parse($at, 'UTC') : null;
    }

    /** @param  list<array<string, mixed>>  $rows */
    private static function insertChunks(array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table(self::MINUTES)->insert($chunk);
        }
    }

    /** Every sample and hourly average of $username, so a project created again under that name starts with none. */
    public static function forget(string $username): void
    {
        foreach ([self::MINUTES, self::HOURS] as $table) {
            DB::table($table)->where('username', $username)->delete();
        }
    }

    /**
     * Average every complete hour not averaged yet into the hourly table. Safe to run as often as wanted:
     * the last averaged hour is recomputed, and nothing older than the minute rows' retention is read.
     *
     * @return int hourly rows written
     */
    public static function rollup(?Carbon $now = null): int
    {
        $now = ($now ?? Carbon::now('UTC'))->copy()->setTimezone('UTC');
        $to = $now->copy()->startOfHour();
        $oldest = $to->copy()->subHours(self::rawHours());

        $last = DB::table(self::HOURS)->where('samples', '>', 0)->max('timestamp');
        $first = $last !== null ? $last : DB::table(self::MINUTES)->min('timestamp');
        if ($first === null) {
            return 0;
        }
        $from = Carbon::parse((string) $first, 'UTC')->startOfHour()->max($oldest);
        if ($from->gte($to)) {
            return 0;
        }

        $rows = self::hourlyRows($from, $to);
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table(self::HOURS)->upsert($chunk, ['username', 'container_id', 'timestamp'], self::ROLLUP_COLUMNS);
        }

        return count($rows);
    }

    /** @return list<array<string, mixed>> */
    private static function hourlyRows(Carbon $from, Carbon $to): array
    {
        return DB::table(self::MINUTES)
            ->selectRaw('username, container_id, '.MetricBuckets::sql(3600).' AS bucket, AVG(cpu_percent) AS cpu_percent, '
                .'AVG(memory_bytes) AS memory_bytes, MAX(memory_limit_bytes) AS memory_limit_bytes, COUNT(*) AS samples, '
                .'MAX(name) AS name, MAX(service) AS service')
            ->where('timestamp', '>=', $from->format('Y-m-d H:i:s'))
            ->where('timestamp', '<', $to->format('Y-m-d H:i:s'))
            ->groupBy(['username', 'container_id'])
            ->groupByRaw('bucket')
            ->get()
            ->map(fn (object $row): array => self::hourlyValues($row))
            ->all();
    }

    /** @return array<string, mixed> */
    private static function hourlyValues(object $row): array
    {
        return [
            'timestamp' => Carbon::createFromTimestampUTC((int) $row->bucket)->format('Y-m-d H:i:s'),
            'username' => (string) $row->username,
            'container_id' => (string) $row->container_id,
            'name' => $row->name,
            'service' => $row->service,
            'cpu_percent' => $row->cpu_percent === null ? null : round((float) $row->cpu_percent, 2),
            'memory_bytes' => $row->memory_bytes === null ? null : (int) round((float) $row->memory_bytes),
            'memory_limit_bytes' => $row->memory_limit_bytes === null ? null : (int) $row->memory_limit_bytes,
            'samples' => (int) $row->samples,
        ];
    }

    /**
     * The disk walk's measurement as the one for its hour, on the project's own hourly row; an hour with no CPU
     * sample yet gets a row with samples 0, which the rollup fills in later.
     */
    public static function recordDisk(string $username, Carbon $at, ?int $files, ?int $docker): void
    {
        DB::table(self::HOURS)->upsert([[
            'timestamp' => $at->copy()->setTimezone('UTC')->startOfHour()->format('Y-m-d H:i:s'),
            'username' => $username,
            'container_id' => self::WHOLE_PROJECT,
            'samples' => 0,
            'files_bytes' => $files,
            'docker_bytes' => $docker,
        ]], ['username', 'container_id', 'timestamp'], self::DISK_COLUMNS);
    }

    /** How long the per-minute rows are kept. */
    public static function rawHours(): int
    {
        return max(2, (int) env('PROJECT_METRICS_RAW_HOURS', 48));
    }

    /** How long the hourly averages are kept. */
    public static function hourlyDays(): int
    {
        return max(1, (int) env('PROJECT_METRICS_LIMIT_DAYS', 30));
    }

    /**
     * The DinD totals from each project's latest recent sample, in one query; a table not migrated yet
     * means no sample rather than a 500 on every project view.
     *
     * @param  list<string>  $usernames
     * @return array<string, array{cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int, sampled_at: string}>
     */
    public static function latestOf(array $usernames, ?Carbon $now = null): array
    {
        if ($usernames === []) {
            return [];
        }
        $since = ($now ?? Carbon::now('UTC'))->copy()->setTimezone('UTC')->subSeconds(self::STALE_SECONDS)->format('Y-m-d H:i:s');

        try {
            $rows = DB::table(self::MINUTES)
                ->joinSub(
                    DB::table(self::MINUTES)
                        ->selectRaw('username, MAX(timestamp) AS latest')
                        ->whereIn('username', $usernames)
                        ->where('container_id', self::WHOLE_PROJECT)
                        ->where('timestamp', '>=', $since)
                        ->groupBy('username'),
                    'newest',
                    fn ($join) => $join->on(self::MINUTES.'.username', '=', 'newest.username')->on(self::MINUTES.'.timestamp', '=', 'newest.latest')
                )
                ->where(self::MINUTES.'.container_id', self::WHOLE_PROJECT)
                ->orderBy(self::MINUTES.'.id')
                ->get([self::MINUTES.'.*']);
        } catch (QueryException) {
            return [];
        }

        $latest = [];
        foreach ($rows as $row) {
            $latest[(string) $row->username] = [
                'cpu_percent' => $row->cpu_percent === null ? null : round((float) $row->cpu_percent, 2),
                'memory_bytes' => $row->memory_bytes === null ? null : (int) $row->memory_bytes,
                'memory_limit_bytes' => $row->memory_limit_bytes === null ? null : (int) $row->memory_limit_bytes,
                'sampled_at' => Carbon::parse((string) $row->timestamp, 'UTC')->toIso8601ZuluString(),
            ];
        }

        return $latest;
    }

    /**
     * The compose service of each container its latest sample saw inside a project (null where the account's daemon did
     * not name it), for the projects in $latest ({@see latestOf()}). A project left out could not be read.
     *
     * @param  array<string, array{sampled_at: string}>  $latest
     * @return array<string, list<?string>>
     */
    public static function containersAtLatest(array $latest): array
    {
        $at = [];
        foreach ($latest as $username => $row) {
            $at[(string) $username] = Carbon::parse($row['sampled_at'])->setTimezone('UTC')->format('Y-m-d H:i:s');
        }
        if ($at === []) {
            return [];
        }

        try {
            $rows = DB::table(self::MINUTES)
                ->whereIn('username', array_keys($at))
                ->whereIn('timestamp', array_values(array_unique($at)))
                ->where('container_id', '!=', self::WHOLE_PROJECT)
                ->orderBy('id')
                ->get(['username', 'timestamp', 'service']);
        } catch (QueryException) {
            return [];
        }

        $services = array_fill_keys(array_keys($at), []);
        foreach ($rows as $row) {
            $username = (string) $row->username;
            if (Carbon::parse((string) $row->timestamp, 'UTC')->format('Y-m-d H:i:s') === $at[$username]) {
                $services[$username][] = is_string($row->service) && $row->service !== '' ? $row->service : null;
            }
        }

        return $services;
    }

    /**
     * When a container inside each project was last sampled, within the minute rows still kept.
     *
     * @param  list<string>  $usernames
     * @return array<string, Carbon>
     */
    public static function containersLastSeen(array $usernames): array
    {
        if ($usernames === []) {
            return [];
        }
        try {
            $rows = DB::table(self::MINUTES)
                ->selectRaw('username, MAX(timestamp) AS seen')
                ->whereIn('username', $usernames)
                ->where('container_id', '!=', self::WHOLE_PROJECT)
                ->groupBy('username')
                ->get();
        } catch (QueryException) {
            return [];
        }

        $seen = [];
        foreach ($rows as $row) {
            if (is_string($row->seen) && $row->seen !== '') {
                $seen[(string) $row->username] = Carbon::parse($row->seen, 'UTC');
            }
        }

        return $seen;
    }

    /**
     * A project's DinD totals over a history range.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{range: string, bucket_seconds: int, from: string, to: string}}
     */
    public static function history(string $username, string $range): array
    {
        $window = MetricBuckets::window($range);

        $rows = self::sampled($window['bucket'])
            ->selectRaw(MetricBuckets::sql($window['bucket']).' AS bucket, AVG(cpu_percent) AS cpu_percent, '
                .'AVG(memory_bytes) AS memory_bytes, MAX(memory_limit_bytes) AS memory_limit_bytes')
            ->where('username', $username)
            ->where('container_id', self::WHOLE_PROJECT)
            ->where('timestamp', '>=', $window['start']->format('Y-m-d H:i:s'))
            ->where('timestamp', '<', $window['end']->copy()->addSeconds($window['bucket'])->format('Y-m-d H:i:s'))
            ->groupByRaw('bucket')
            ->get();

        $byBucket = [];
        foreach ($rows as $row) {
            $byBucket[(int) $row->bucket] = self::bucketValues($row);
        }
        foreach (self::diskBuckets($username, $window) as $bucket => $disk) {
            $byBucket[$bucket] = ($byBucket[$bucket] ?? []) + $disk;
        }

        return [
            'data' => MetricBuckets::periods($window['start'], $window['end'], $window['bucket'], $byBucket),
            'meta' => MetricBuckets::meta($range, $window),
        ];
    }

    /**
     * Each container of a project with its history over a range.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{range: string, bucket_seconds: int, from: string, to: string}}
     */
    public static function containerHistory(string $username, string $range): array
    {
        $window = MetricBuckets::window($range);
        $rows = self::sampled($window['bucket'])
            ->selectRaw('container_id, '.MetricBuckets::sql($window['bucket']).' AS bucket, AVG(cpu_percent) AS cpu_percent, '
                .'AVG(memory_bytes) AS memory_bytes, MAX(memory_limit_bytes) AS memory_limit_bytes, MAX(name) AS name, MAX(service) AS service')
            ->where('username', $username)
            ->where('container_id', '<>', self::WHOLE_PROJECT)
            ->where('timestamp', '>=', $window['start']->format('Y-m-d H:i:s'))
            ->where('timestamp', '<', $window['end']->copy()->addSeconds($window['bucket'])->format('Y-m-d H:i:s'))
            ->groupBy('container_id')
            ->groupByRaw('bucket')
            ->get();

        $containers = [];
        foreach ($rows as $row) {
            $id = (string) $row->container_id;
            $containers[$id]['name'] ??= $row->name;
            $containers[$id]['service'] ??= $row->service;
            $containers[$id]['buckets'][(int) $row->bucket] = self::bucketValues($row);
        }

        $data = [];
        foreach ($containers as $id => $c) {
            $data[] = [
                'container_id' => $id,
                'name' => $c['name'],
                'service' => $c['service'],
                'history' => MetricBuckets::periods($window['start'], $window['end'], $window['bucket'], $c['buckets']),
            ];
        }

        return ['data' => $data, 'meta' => MetricBuckets::meta($range, $window)];
    }

    /**
     * Every project's DinD totals in [from, to), one point per `$step` seconds that has samples: the minute rows for a
     * step under an hour, the hourly averages otherwise.
     *
     * @param  list<string>  $usernames
     * @return array<string, list<array{period: string, cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int}>>
     */
    public static function totalsBetween(array $usernames, Carbon $from, Carbon $to, int $step): array
    {
        $rows = self::windowQuery($usernames, $from, $to, $step)
            ->where('container_id', self::WHOLE_PROJECT)
            ->selectRaw('username')
            ->groupBy('username')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row->username][] = self::point($row);
        }

        return $totals;
    }

    /**
     * Every project's containers in [from, to), keyed by compose service (else name), as totalsBetween() does it.
     *
     * @param  list<string>  $usernames
     * @return array<string, array<string, list<array{period: string, cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int}>>>
     */
    public static function containersBetween(array $usernames, Carbon $from, Carbon $to, int $step): array
    {
        $key = 'COALESCE(service, name, container_id)';
        $rows = self::windowQuery($usernames, $from, $to, $step)
            ->where('container_id', '<>', self::WHOLE_PROJECT)
            ->selectRaw("username, {$key} AS container_key")
            ->groupBy('username')
            ->groupByRaw($key)
            ->get();

        $containers = [];
        foreach ($rows as $row) {
            $containers[(string) $row->username][(string) $row->container_key][] = self::point($row);
        }

        return $containers;
    }

    /** @param  list<string>  $usernames */
    private static function windowQuery(array $usernames, Carbon $from, Carbon $to, int $step): Builder
    {
        return self::sampled($step)
            ->selectRaw(MetricBuckets::sql($step).' AS bucket, AVG(cpu_percent) AS cpu_percent, '
                .'AVG(memory_bytes) AS memory_bytes, MAX(memory_limit_bytes) AS memory_limit_bytes')
            ->whereIn('username', $usernames)
            ->where('timestamp', '>=', $from->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'))
            ->where('timestamp', '<', $to->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'))
            ->groupByRaw('bucket')
            ->orderBy('bucket');
    }

    /** @return array{period: string, cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int} */
    private static function point(object $row): array
    {
        return ['period' => Carbon::createFromTimestampUTC((int) $row->bucket)->format('Y-m-d H:i:s')] + self::bucketValues($row);
    }

    /**
     * Each container's latest sample; none when the project has no recent one.
     *
     * @return list<array<string, mixed>>
     */
    public static function latestContainers(string $username): array
    {
        $since = Carbon::now('UTC')->subSeconds(self::STALE_SECONDS)->format('Y-m-d H:i:s');
        $latest = DB::table(self::MINUTES)
            ->where('username', $username)
            ->where('container_id', '<>', self::WHOLE_PROJECT)
            ->where('timestamp', '>=', $since)
            ->max('timestamp');
        if ($latest === null) {
            return [];
        }

        return DB::table(self::MINUTES)
            ->where('username', $username)
            ->where('container_id', '<>', self::WHOLE_PROJECT)
            ->where('timestamp', $latest)
            ->orderBy('name')
            ->get()
            ->map(fn (object $row): array => [
                'container_id' => (string) $row->container_id,
                'name' => $row->name,
                'service' => $row->service,
                'cpu_percent' => $row->cpu_percent === null ? null : round((float) $row->cpu_percent, 2),
                'memory_bytes' => $row->memory_bytes === null ? null : (int) $row->memory_bytes,
                'memory_limit_bytes' => $row->memory_limit_bytes === null ? null : (int) $row->memory_limit_bytes,
                'sampled_at' => Carbon::parse((string) $row->timestamp, 'UTC')->toIso8601ZuluString(),
            ])
            ->all();
    }

    /**
     * Busy share of one core between two samples (100 is one core); null for a first sample or a restart.
     *
     * @param  ?array{usec: int, at: Carbon}  $previous
     */
    public static function cpuPercent(?array $previous, ?int $usec, Carbon $now): ?float
    {
        if ($previous === null || $usec === null) {
            return null;
        }
        $elapsed = $now->getTimestamp() - $previous['at']->getTimestamp();
        $used = $usec - $previous['usec'];
        if ($elapsed <= 0 || $used < 0) {
            return null;
        }

        return round($used / ($elapsed * 1_000_000) * 100, 2);
    }

    /**
     * `listed` is the host's word that every running container was checked, so a project it did not name is not running.
     *
     * @return array{
     *   projects: array<string, array{memory: ?int, limit: ?int, usec: ?int}>,
     *   containers: list<array{username: string, id: string, name: ?string, service: ?string, memory: ?int, limit: ?int, usec: ?int}>,
     *   listed: bool
     * }
     */
    public static function parse(string $out): array
    {
        $projects = [];
        $containers = [];
        $listed = false;

        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            $f = explode("\t", $line);
            if ($f === ['L']) {
                $listed = true;
            } elseif (($f[0] ?? '') === 'P' && count($f) === 6 && $f[1] !== '') {
                $projects[$f[1]] = self::usage($f[2], $f[3], $f[4], $f[5]);
            } elseif (($f[0] ?? '') === 'C' && count($f) === 9 && $f[1] !== '' && preg_match('/^[0-9a-f]{12,64}$/', $f[2]) === 1) {
                $containers[] = [
                    'username' => $f[1],
                    'id' => $f[2],
                    'name' => $f[3] !== '' ? $f[3] : null,
                    'service' => $f[4] !== '' ? $f[4] : null,
                ] + self::usage($f[5], $f[6], $f[7], $f[8]);
            }
        }

        return ['projects' => $projects, 'containers' => self::heldToProjectLimit($containers, $projects), 'listed' => $listed];
    }

    /**
     * The project's DinD cgroup is every container's parent, so the lower of the two limits is the one that holds.
     *
     * @param  list<array{username: string, id: string, name: ?string, service: ?string, memory: ?int, limit: ?int, usec: ?int}>  $containers
     * @param  array<string, array{memory: ?int, limit: ?int, usec: ?int}>  $projects
     * @return list<array{username: string, id: string, name: ?string, service: ?string, memory: ?int, limit: ?int, usec: ?int}>
     */
    private static function heldToProjectLimit(array $containers, array $projects): array
    {
        return array_map(static function (array $container) use ($projects): array {
            $container['limit'] = self::lowerLimit($container['limit'], $projects[$container['username']]['limit'] ?? null);

            return $container;
        }, $containers);
    }

    private static function lowerLimit(?int $own, ?int $parent): ?int
    {
        if ($own === null || $parent === null) {
            return $own ?? $parent;
        }

        return min($own, $parent);
    }

    /**
     * Memory as `docker stats` reports it: the cgroup's less its droppable page cache; `max` is "no limit".
     *
     * @return array{memory: ?int, limit: ?int, usec: ?int}
     */
    private static function usage(string $current, string $max, string $inactive, string $usec): array
    {
        $current = ctype_digit($current) ? (int) $current : null;
        $inactive = ctype_digit($inactive) ? (int) $inactive : 0;

        return [
            'memory' => $current === null ? null : max(0, $current - $inactive),
            'limit' => ctype_digit($max) ? (int) $max : null,
            'usec' => ctype_digit($usec) ? (int) $usec : null,
        ];
    }

    /** Minute rows are kept two days and hourly averages the month, so an hour bucket reads the averages. */
    private static function table(int $bucket): string
    {
        return $bucket >= 3600 ? self::HOURS : self::MINUTES;
    }

    /** The rows that hold CPU and memory at a bucket size: an hour with only a disk measurement holds none. */
    private static function sampled(int $bucket): Builder
    {
        $table = self::table($bucket);
        $query = DB::table($table);

        return $table === self::HOURS ? $query->where('samples', '>', 0) : $query;
    }

    /**
     * The last disk measurement in each bucket of the window. Disk is kept per hour, so a bucket under an hour has
     * one only at the start of an hour.
     *
     * @param  array{start: Carbon, end: Carbon, bucket: int}  $window
     * @return array<int, array{files_bytes: ?int, docker_bytes: ?int, total_bytes: ?int}>
     */
    private static function diskBuckets(string $username, array $window): array
    {
        $rows = DB::table(self::HOURS)
            ->where('username', $username)
            ->where('container_id', self::WHOLE_PROJECT)
            ->where(fn (Builder $q) => $q->whereNotNull('files_bytes')->orWhereNotNull('docker_bytes'))
            ->where('timestamp', '>=', $window['start']->format('Y-m-d H:i:s'))
            ->where('timestamp', '<', $window['end']->copy()->addSeconds($window['bucket'])->format('Y-m-d H:i:s'))
            ->orderBy('timestamp')
            ->get(['timestamp', ...self::DISK_COLUMNS]);

        $buckets = [];
        foreach ($rows as $row) {
            $at = Carbon::parse((string) $row->timestamp, 'UTC')->timestamp;
            $buckets[$at - ($at % $window['bucket'])] = self::diskValues($row);
        }

        return $buckets;
    }

    /** @return array{files_bytes: ?int, docker_bytes: ?int, total_bytes: ?int} */
    private static function diskValues(object $row): array
    {
        $files = $row->files_bytes === null ? null : (int) $row->files_bytes;
        $docker = $row->docker_bytes === null ? null : (int) $row->docker_bytes;

        return [
            'files_bytes' => $files,
            'docker_bytes' => $docker,
            'total_bytes' => $files === null && $docker === null ? null : (int) $files + (int) $docker,
        ];
    }

    /** @return array{cpu_percent: ?float, memory_bytes: ?int, memory_limit_bytes: ?int} */
    private static function bucketValues(object $row): array
    {
        return [
            'cpu_percent' => $row->cpu_percent === null ? null : round((float) $row->cpu_percent, 2),
            'memory_bytes' => $row->memory_bytes === null ? null : (int) round((float) $row->memory_bytes),
            'memory_limit_bytes' => $row->memory_limit_bytes === null ? null : (int) $row->memory_limit_bytes,
        ];
    }

    /**
     * The last CPU counter of each project and container, from the previous sample.
     *
     * @return array{projects: array<string, array{usec: int, at: Carbon}>, containers: array<string, array{usec: int, at: Carbon}>}
     */
    private function previous(Carbon $now): array
    {
        $rows = DB::table(self::MINUTES)
            ->where('timestamp', '>=', $now->copy()->subSeconds(self::STALE_SECONDS)->format('Y-m-d H:i:s'))
            ->where('timestamp', '<', $now->format('Y-m-d H:i:s'))
            ->whereNotNull('cpu_usage_usec')
            ->orderBy('timestamp')
            ->get(['username', 'container_id', 'timestamp', 'cpu_usage_usec']);

        $result = ['projects' => [], 'containers' => []];
        foreach ($rows as $row) {
            $counter = ['usec' => (int) $row->cpu_usage_usec, 'at' => Carbon::parse((string) $row->timestamp, 'UTC')];
            if ((string) $row->container_id === self::WHOLE_PROJECT) {
                $result['projects'][(string) $row->username] = $counter;
            } else {
                $result['containers'][(string) $row->container_id] = $counter;
            }
        }

        return $result;
    }
}
