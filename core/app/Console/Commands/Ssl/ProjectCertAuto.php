<?php

namespace App\Console\Commands\Ssl;

use App\Lib\Ssl\AutomaticCertificates;
use App\Lib\Ssl\Issuers;
use Illuminate\Console\Command;

/**
 * Gives project domains still on the engine's self-signed certificate a trusted one once their DNS points here.
 */
class ProjectCertAuto extends Command
{
    protected $signature = 'ssl:project-cert:auto';

    protected $description = 'Obtain certificates for project domains still on a self-signed one whose DNS points here';

    public function handle(AutomaticCertificates $certificates): int
    {
        if (! Issuers::automaticIssuanceEnabled()) {
            $this->line('Automatic certificates are off (ssl_auto_issuance)');

            return self::SUCCESS;
        }

        $result = $certificates->run();
        foreach ($result['issued'] as $name) {
            $this->info("issued {$name}");
        }
        foreach ($result['failures'] as $failure) {
            $this->error("could not issue {$failure}");
        }
        $this->line(count($result['issued']).' issued, '.count($result['waiting']).' waiting for DNS, '.count($result['failures']).' failed');

        return $result['failures'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
