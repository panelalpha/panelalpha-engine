<?php

namespace App\Console\Commands\Deploy;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\ProjectCache;
use App\Models\User;
use App\System;
use Illuminate\Console\Command;

/**
 * Delete the host caches of projects that have not deployed recently.
 *
 * The caches only speed up the next deploy (~/project is cloned afresh each time); nothing reads them in
 * between, and a Laravel site with a Vite front end holds ~300MB. The whole directory goes, node_modules
 * included: reusing it needs a byte-identical lockfile, which a long-idle project rarely still has.
 *
 * scripts/prune-project-caches.sh does the work on the host. This command picks the window, protects deploys in
 * flight, and reports.
 */
class PruneProjectCaches extends Command
{
    public const DEFAULT_MAX_AGE = '24h';

    protected $signature = 'deploy:cache:prune
        {--older-than= : Delete caches untouched for longer than this, e.g. 24h, 7d (default 24h)}
        {--dry-run : Print what would be deleted and exit}';

    protected $description = 'Delete host build caches for projects that have not deployed recently';

    public function handle(): int
    {
        try {
            $window = $this->stringOption('older-than') ?? self::DEFAULT_MAX_AGE;
            $maxAge = ProjectCache::parseDuration($window);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $skip = $this->deployingNow();
        if ($skip !== []) {
            $this->line('Skipping '.implode(', ', $skip).' — deploy in flight');
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            $output = (new System)->exec(
                ProjectCache::pruneArgv((int) $maxAge, $dryRun, $skip),
                [],
                900
            );
        } catch (\Exception $e) {
            $this->error('Could not prune project caches: '.$e->getMessage());

            return 1;
        }

        $rows = ProjectCache::parseReport($output);
        if ($rows === []) {
            $this->info("No project cache has been idle longer than {$window}.");

            return 0;
        }

        $this->renderReport($rows);

        $failed = array_filter($rows, static fn (array $r): bool => $r['action'] === 'failed');
        $freed = array_sum(array_map(
            static fn (array $r): int => $r['action'] === 'failed' ? 0 : $r['bytes'],
            $rows
        ));

        $this->info(sprintf(
            '%s %s across %d project(s)',
            $dryRun ? 'Would free' : 'Freed',
            $this->formatBytes($freed),
            count($rows) - count($failed)
        ));
        if ($failed !== []) {
            $this->warn(count($failed).' could not be removed');
        }

        return 0;
    }

    /**
     * Accounts with a deploy in flight, which keep their caches: deleting one under a build fails the deploy,
     * and `--older-than=1m` can get past the script's own age check.
     *
     * @return list<string>
     */
    private function deployingNow(): array
    {
        $running = [];
        foreach (User::query()->pluck('username') as $username) {
            if (! is_string($username) || $username === '') {
                continue;
            }
            try {
                $logger = DeployLogger::current($username);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            if ($logger !== null && $logger->isRunning()) {
                $running[] = $username;
            }
        }

        return $running;
    }

    /**
     * @param  list<array{path: string, bytes: int, age: int, action: string}>  $rows
     */
    private function renderReport(array $rows): void
    {
        $table = [];
        foreach ($rows as $row) {
            $table[] = [
                basename($row['path']),
                $this->formatAge($row['age']),
                $this->formatBytes($row['bytes']),
                $row['action'],
            ];
        }

        $this->table(['Project', 'Last deploy', 'Size', ''], $table);
    }

    private function formatAge(int $seconds): string
    {
        if ($seconds >= 86400) {
            return round($seconds / 86400, 1).'d ago';
        }
        if ($seconds >= 3600) {
            return round($seconds / 3600, 1).'h ago';
        }

        return max(0, (int) round($seconds / 60)).'m ago';
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1).'G';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576).'M';
        }

        return $bytes.'B';
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
