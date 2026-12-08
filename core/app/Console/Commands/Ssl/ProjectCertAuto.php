<?php

namespace App\Console\Commands\Ssl;

use App\Lib\Ssl\AutomaticCertificates;
use App\Lib\Ssl\Issuers;
use App\Models\CertificateAttempt;
use Illuminate\Console\Command;

/**
 * Gives project domains still on the engine's self-signed certificate a trusted one once their DNS points here.
 */
class ProjectCertAuto extends Command
{
    protected $signature = 'ssl:project-cert:auto
                            {--domain= : Only this name, now, whatever its wait}';

    protected $description = 'Obtain certificates for project domains still on a self-signed one whose DNS points here';

    public function handle(AutomaticCertificates $certificates): int
    {
        if (! Issuers::automaticIssuanceEnabled()) {
            $this->line('Automatic certificates are off (ssl_auto_issuance)');

            return self::SUCCESS;
        }

        $only = $this->option('domain');
        $only = is_string($only) && trim($only) !== '' ? strtolower(trim($only)) : null;
        $result = $certificates->run($only);
        if ($only !== null) {
            return $this->reportOne($only, $result);
        }

        foreach ($result['issued'] as $name) {
            $this->info("issued {$name}");
        }
        foreach ($result['failures'] as $failure) {
            $this->error("could not issue {$failure}");
        }
        // A rate limit is the authority's schedule, not a fault: a warning, and the run still succeeds.
        foreach ($result['rate_limited'] as $limited) {
            $this->warn("rate limited, waiting for the authority's retry time: {$limited}");
        }
        $line = count($result['issued']).' issued, '.count($result['waiting']).' waiting for DNS, '.count($result['failures']).' failed';
        if ($result['rate_limited'] !== []) {
            $line .= ', '.count($result['rate_limited']).' rate limited';
        }
        $this->line($line);

        return $result['failures'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * One line saying what became of the name, for the installer to repeat.
     *
     * @param  array{issued: list<string>, waiting: list<string>, failures: list<string>, skipped: array<string, string>, rate_limited: list<string>}  $result
     */
    private function reportOne(string $name, array $result): int
    {
        if (in_array($name, $result['issued'], true)) {
            $this->info("issued {$name}");

            return self::SUCCESS;
        }
        if (in_array($name, $result['waiting'], true)) {
            $this->line("waiting {$name}: ".(CertificateAttempt::for($name)->last_reason ?? 'not ready yet'));

            return self::SUCCESS;
        }
        if (isset($result['skipped'][$name])) {
            $this->line("skipped {$name}: {$result['skipped'][$name]}");

            return self::SUCCESS;
        }
        foreach ($result['rate_limited'] as $limited) {
            $this->warn("rate limited {$limited}");

            return self::SUCCESS;
        }
        foreach ($result['failures'] as $failure) {
            $this->error("could not issue {$failure}");

            return self::FAILURE;
        }
        $this->error("{$name} is not a domain on this engine");

        return self::FAILURE;
    }
}
