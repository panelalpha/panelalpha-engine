<?php

namespace App\Lib\Usage;

use App\Exceptions\NotFoundException;
use App\Integrations\Statistics\Statistics;
use App\Lib\Host\ProjectDisk;
use App\Lib\Limits\ResourceLimit;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Resource usage and transfer for a project, shared by the API and the CLI. */
class ProjectUsage
{
    public function __construct(private Statistics $statistics) {}

    /**
     * Storage is the background measurement, `du` only before the first one; only a DinD account keeps its
     * containers' logs inside its own home. MySQL data is asked of the database server on each call. A DinD
     * project's deploys stop when its files and its Docker data together pass the disk limit, so docker carries it too.
     *
     * @return array<string, array{usage: mixed, maximum: mixed}>
     */
    public function summary(User $user, ?System $system = null): array
    {
        $project = $user->project($system);
        $disk = ProjectDisk::latest((string) $user->username);
        $diskUsage = $disk !== null && $disk['files_bytes'] !== null
            ? (int) ceil($disk['files_bytes'] / 1048576)
            : $project->fileManager()->diskUsage();
        $inContainers = $project->runtime() instanceof Dind;
        $logBytes = $inContainers ? $project->fileManager()->containerLogBytes() : 0;

        $counters = self::counters($user);

        return [
            'storage' => [
                'usage' => $diskUsage,
                'maximum' => $user->getDiskSpaceLimit(),
            ],
            'logs' => [
                'usage' => $logBytes,
                'maximum' => null,
            ],
            'docker' => [
                'usage' => $disk['docker_bytes'] ?? null,
                'maximum' => $inContainers ? ResourceLimit::scaled($user->getDiskSpaceLimit(), 1048576) : null,
            ],
            'mysql_storage' => [
                'usage' => self::mysqlBytes($user, $system),
                'maximum' => null,
            ],
            ...$this->transferAndCounts($user, $counters),
        ];
    }

    /**
     * Database files live on the database server, outside the home and its quota, so neither storage nor docker counts
     * them. Null when the database server could not say: the rest of the usage still answers.
     */
    private static function mysqlBytes(User $user, ?System $system): ?int
    {
        $names = array_values(array_filter(array_map(static fn ($db): string => (string) $db->database, $user->getMysqlDatabases())));
        if ($names === []) {
            return 0;
        }

        try {
            return ($system ?? app(System::class))->mysql()->databases()->totalSize($names);
        } catch (\Throwable $e) {
            Log::warning("Could not read the size of the MySQL databases of {$user->username}: {$e->getMessage()}");

            return null;
        }
    }

    private static function counters(User $user): object
    {
        $query = 'SELECT ';
        $query .= "(SELECT COUNT(*) FROM domains WHERE user_id = ? AND type = 'addon') AS addon_domains, ";
        $query .= "(SELECT COUNT(*) FROM domains WHERE user_id = ? AND type = 'sub') AS subdomains, ";
        $query .= '(SELECT COUNT(*) FROM ftp_accounts WHERE user_id = ?) AS ftp_accounts, ';
        $query .= '(SELECT COUNT(*) FROM sftp_accounts WHERE user_id = ?) AS sftp_accounts, ';
        $query .= '(SELECT COUNT(*) FROM mysql_databases WHERE user_id = ?) AS mysql_databases, ';
        $query .= '(SELECT COUNT(*) FROM pgsql_databases WHERE user_id = ?) AS pgsql_databases';

        $result = DB::select($query, array_fill(0, 6, $user->id));
        /** @var object $counters */
        $counters = $result[0];

        return $counters;
    }

    /** @return array<string, array{usage: mixed, maximum: mixed}> */
    private function transferAndCounts(User $user, object $counters): array
    {
        return [
            'bandwidth' => [
                'usage' => $this->statistics->projectCalendarMonthBytes($this->domainNames($user)),
                'maximum' => ResourceLimit::scaled($user->getBandwidthLimit(), 1024 * 1024),
            ],
            'addon_domains' => [
                'usage' => $counters->addon_domains,
                'maximum' => $user->getAddonDomainsLimit(),
            ],
            'subdomains' => [
                'usage' => $counters->subdomains,
                'maximum' => $user->getSubdomainsLimit(),
            ],
            'ftp_accounts' => [
                'usage' => $counters->ftp_accounts,
                'maximum' => $user->getFtpAccountsLimit(),
            ],
            'sftp_accounts' => [
                'usage' => $counters->sftp_accounts,
                'maximum' => $user->getSftpAccountsLimit(),
            ],
            'mysql_databases' => [
                'usage' => $counters->mysql_databases,
                'maximum' => $user->getMysqlDatabasesLimit(),
            ],
            'pgsql_databases' => [
                'usage' => $counters->pgsql_databases,
                'maximum' => $user->getPgsqlDatabasesLimit(),
            ],
        ];
    }

    /**
     * Transfer per bucket. An empty series is an object, so it answers `{}` as the document says.
     *
     * @return array<string, int>|\stdClass
     */
    public function projectBandwidth(User $user, string $start, string $end, string $groupBy): array|\stdClass
    {
        $series = $this->statistics->projectBandwidth($this->domainNames($user), $start, $end, $groupBy);

        return $series === [] ? new \stdClass : $series;
    }

    public function ownedDomain(User $user, string $domain): ?Domain
    {
        /** @var ?Domain */
        return $user->domains()->getQuery()->where('domain', $domain)->first();
    }

    public function ownedDomainOrFail(User $user, string $domain): Domain
    {
        return $this->ownedDomain($user, $domain)
            ?? throw new NotFoundException("Domain '{$domain}' not found for project '{$user->username}'.");
    }

    /**
     * @return list<string>
     */
    private function domainNames(User $user): array
    {
        return $user->domains()->pluck('domain')->all();
    }
}
