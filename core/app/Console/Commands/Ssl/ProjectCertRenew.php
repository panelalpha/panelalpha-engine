<?php

namespace App\Console\Commands\Ssl;

use App\Console\Commands\Concerns\ReadsWholeNumberOptions;
use App\Lib\Ssl\CertificateStatus;
use App\Lib\Ssl\EngineCertificate;
use App\Lib\Ssl\Issuer;
use App\Lib\Ssl\ProjectCertificate;
use App\Models\Domain;
use App\System\Project\Domain as ProjectDomain;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Renew the Let's Encrypt certificates the engine issued. Renewals are exempt from the new-certificate rate
 * limit, so this runs daily.
 *
 * An installed certificate is left alone; a domain still on the self-signed certificate is left to
 * `ssl:project-cert:auto` or `ssl:project-cert:request`. A name the engine's own certificate covers, the
 * server's own name first, gets that certificate again, even in a shared zone the project issuer refuses.
 */
class ProjectCertRenew extends Command
{
    use ReadsWholeNumberOptions;

    /** Let's Encrypt's own advice: renew with a third of the life left. */
    private const RENEW_BELOW_DAYS = 30;

    protected $signature = 'ssl:project-cert:renew
        {--days= : renew certificates with fewer than this many days left (default 30)}
        {--domain= : only this domain}
        {--force : renew regardless of how much life is left}
        {--staging : renew against Let\'s Encrypt staging: untrusted, but spends no production rate limit}
        {--dry-run : list what would be renewed, request nothing}';

    protected $description = 'Renew project domain certificates that are close to expiring';

    public function handle(): int
    {
        $threshold = $this->wholeNumberOption('days', 1, self::RENEW_BELOW_DAYS);
        if ($threshold === null) {
            return self::FAILURE;
        }
        $only = $this->option('domain');
        $query = Domain::query();
        if (is_string($only) && $only !== '') {
            $query->where('domain', strtolower(trim($only)));
            if (! $query->exists()) {
                $this->error("No domain '{$only}' on this engine.");

                return self::FAILURE;
            }
        }
        $issuer = $this->issuer((bool) $this->option('staging'));

        $renewed = 0;
        $failed = 0;

        // Pages, not a cursor: an open cursor pins SQLite's read snapshot, and once
        // anything else writes during the HTTP-01 check, recording details.ssl fails.
        foreach ($query->lazyById() as $model) {
            $name = $model->domain;
            $fromEngine = $this->engineCovers($name);

            if (! $fromEngine && $issuer->ineligibleReason($name) !== null) {
                continue;
            }

            $connection = $this->projectDomain($model);
            if (! $connection->hasSslCertificate()) {
                continue;
            }

            $info = $connection->getSslCertificateInfo();
            if ($this->installedByHand($connection, $info, $name)) {
                continue;
            }

            $status = CertificateStatus::of($info, $name);

            if (! $this->isDue($status, $threshold)) {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("would renew {$name} ({$status['status']}, {$status['days_remaining']} days left)");
                $renewed++;

                continue;
            }

            try {
                $fromEngine ? $connection->generateCertificate() : $issuer->issue($connection);
                $connection->rebuild();
                ProjectCertificate::remember($model->user);
                $this->info("renewed {$name}");
                $renewed++;
            } catch (\Throwable $e) {
                // One domain's authority problem is not the next domain's.
                $this->error("could not renew {$name}: ".$e->getMessage());
                Log::warning("Certificate renewal failed for {$name}: ".$e->getMessage());
                $failed++;
            }
        }

        $this->line($this->option('dry-run') ? "would renew {$renewed}" : "{$renewed} renewed, {$failed} failed");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Due when it is running out, already expired, or no longer signed by
     * anyone — never when it is a self-signed certificate this engine put
     * there on purpose.
     *
     * @param  array{status: string, self_signed: bool, days_remaining: ?int}  $status
     */
    private function isDue(array $status, int $threshold): bool
    {
        if ($status['self_signed'] ?? false) {
            return false;
        }
        if ($this->option('force')) {
            return true;
        }
        if ($status['status'] === CertificateStatus::EXPIRED) {
            return true;
        }

        return $status['days_remaining'] !== null && $status['days_remaining'] < $threshold;
    }

    /**
     * A certificate somebody installed is theirs to renew: the issuer here asks for the domain's own name
     * alone, so a renewal would drop names the installed one had. One the engine issued carries its mark; an
     * unmarked Let's Encrypt certificate for this name alone is also taken as the engine's.
     *
     * @param  array<string, mixed>  $info
     */
    private function installedByHand(ProjectDomain $connection, array $info, string $name): bool
    {
        if ($this->certificateKind($connection) !== 'custom') {
            return false;
        }
        $names = array_values(array_unique(array_map(
            static fn (mixed $n): string => strtolower(rtrim((string) $n, '.')),
            (array) ($info['domains'] ?? [])
        )));

        return ! ($names === [strtolower($name)] && str_contains((string) ($info['issuer_name'] ?? ''), "Let's Encrypt"));
    }

    protected function certificateKind(ProjectDomain $connection): string
    {
        return $connection->certificateKind();
    }

    protected function issuer(bool $staging): Issuer
    {
        return ProjectCertificate::issuer($staging);
    }

    protected function engineCovers(string $name): bool
    {
        return (new EngineCertificate)->covering($name) !== null;
    }

    protected function projectDomain(Domain $model): ProjectDomain
    {
        return $model->projectDomain();
    }
}
