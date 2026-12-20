<?php

namespace App\Console\Commands\System;

use App\Lib\Ssl\LocalApiCertificate;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Keeps the engine-internal CA and the local API's certificate in place. Run by core's entrypoint as root, before
 * nginx starts, so it writes the files itself: the root broker may not answer yet.
 */
class LocalApiCertificateCommand extends Command
{
    protected $signature = 'system:local-api:certificate
        {--dir=/root/crt/internal : Where the CA and the server certificate are kept}';

    protected $description = 'Make or renew the engine-internal certificate projects on this host reach the API with';

    public function handle(): int
    {
        $dir = rtrim((string) $this->option('dir'), '/');
        try {
            $this->ensure($dir);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        return 0;
    }

    private function ensure(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        [$ca, $caKey, $renewed] = $this->authority($dir);
        $server = self::contents($dir, LocalApiCertificate::SERVER_CERT);
        $serverKey = self::contents($dir, LocalApiCertificate::SERVER_KEY);
        if (! $renewed && $server !== null && $serverKey !== null
            && LocalApiCertificate::serves($server, $ca) && LocalApiCertificate::pairs($server, $serverKey)) {
            $this->line('The local API certificate for '.LocalApiCertificate::NAME.' is in place.');

            return;
        }

        [$server, $serverKey] = LocalApiCertificate::issueServer($ca, $caKey);
        self::write($dir, LocalApiCertificate::SERVER_KEY, $serverKey, 0600);
        self::write($dir, LocalApiCertificate::SERVER_CERT, $server, 0644);
        $this->info('Issued the local API certificate for '.LocalApiCertificate::NAME.'.');
    }

    /** @return array{0: string, 1: string, 2: bool} the CA certificate, its key and whether it was made now */
    private function authority(string $dir): array
    {
        $ca = self::contents($dir, LocalApiCertificate::CA_CERT);
        $key = self::contents($dir, LocalApiCertificate::CA_KEY);
        if ($ca !== null && $key !== null && LocalApiCertificate::pairs($ca, $key)) {
            return [$ca, $key, false];
        }

        [$ca, $key] = LocalApiCertificate::issueAuthority();
        self::write($dir, LocalApiCertificate::CA_KEY, $key, 0600);
        self::write($dir, LocalApiCertificate::CA_CERT, $ca, 0644);
        $this->warn('Made a new engine-internal CA: projects allowed to use the API need it again (pae system:api-access:refresh).');

        return [$ca, $key, true];
    }

    private static function contents(string $dir, string $file): ?string
    {
        $path = $dir.'/'.$file;
        $contents = is_file($path) ? @file_get_contents($path) : false;

        return $contents === false || trim($contents) === '' ? null : $contents;
    }

    private static function write(string $dir, string $file, string $contents, int $mode): void
    {
        $staged = $dir.'/.'.$file.'.'.bin2hex(random_bytes(4));
        if (@file_put_contents($staged, $contents) === false || ! @chmod($staged, $mode) || ! @rename($staged, $dir.'/'.$file)) {
            @unlink($staged);
            throw new RuntimeException("Cannot write {$dir}/{$file}.");
        }
    }
}
