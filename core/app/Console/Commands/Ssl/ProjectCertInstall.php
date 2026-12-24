<?php

namespace App\Console\Commands\Ssl;

use App\Exceptions\ProblemException;
use App\Http\Requests\DomainInstallSslCertRequest;
use App\Lib\Ssl\ProjectCertificate;
use App\Models\Domain;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

/**
 * Install a certificate the operator has on a project domain. `PUT /projects/{u}/domains/{d}/install-ssl-cert` does the
 * same, but never on the panel's own project, which the API hides.
 *
 * The certificate and its key come on standard input, so the key is in no argument list.
 */
class ProjectCertInstall extends Command
{
    protected $signature = 'ssl:project-cert:install
        {domain : the project domain; the certificate, its chain and its private key are read as PEM from standard input}';

    protected $description = 'Install a certificate of your own on a project domain (PEM on standard input)';

    public function handle(): int
    {
        $name = strtolower(trim((string) $this->argument('domain')));
        $model = Domain::where('domain', $name)->first();

        if (! $model) {
            $this->error("No project domain called {$name} on this engine.");

            return self::FAILURE;
        }

        [$cert, $key] = self::split($this->standardInput());
        $problems = DomainInstallSslCertRequest::problems($name, $cert, $key);
        if ($problems !== []) {
            array_map($this->error(...), $problems);

            return self::FAILURE;
        }

        try {
            if (! ProjectCertificate::install($model, $cert, $key)) {
                $this->error("{$name} was deleted while its certificate was being installed.");

                return self::FAILURE;
            }
        } catch (ProblemException $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error("Could not install the certificate on {$name}: ".$e->getMessage());

            return self::FAILURE;
        }

        $this->info("installed {$name}");

        return self::SUCCESS;
    }

    /** @return array{string, string} the certificates and the private key, in the order given */
    private static function split(string $pem): array
    {
        preg_match_all('/-----BEGIN ([A-Z0-9 ]+)-----.*?-----END \1-----/s', $pem, $blocks, PREG_SET_ORDER);
        $parts = [false => [], true => []];
        foreach ($blocks as [$block, $type]) {
            if ($type !== 'EC PARAMETERS') {
                $parts[str_ends_with($type, 'PRIVATE KEY')][] = $block;
            }
        }

        return [implode("\n", $parts[false]), implode("\n", $parts[true])];
    }

    private function standardInput(): string
    {
        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;

        return (string) stream_get_contents($stream ?? STDIN);
    }
}
