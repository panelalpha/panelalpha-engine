<?php

namespace App\System\Project\PhpHosting;

use App\System\Project\PhpHosting;

/**
 * The `php` an account's cron jobs and shell run. The account image links it (/usr/bin/php, through
 * /etc/alternatives/php) to one PHP of its own, while the site runs the version the project selected: a job that
 * needed 8.3 failed every run on 8.2 while the same file served by the site worked. The link follows the main
 * domain's version, as WP-CLI does: at boot from entrypoint-init.d, and at once on every change.
 */
final class PhpCli
{
    public const SCRIPT = 'php-cli.sh';

    public const ALTERNATIVE = '/etc/alternatives/php';

    public const LINK = '/usr/bin/php';

    public function __construct(private readonly PhpHosting $project) {}

    /**
     * Points `php` at $version's CLI, where each image keeps it: LiteSpeed's lsphp, then the distribution's and the
     * image's own phpX.Y. An image without it keeps its own. Never fails, as entrypoint.sh stops the boot on the first
     * script that does. A `php` that is a file of the image's own, not a link, is left as it is.
     */
    public static function script(string $version): string
    {
        $alternative = self::ALTERNATIVE;
        $link = self::LINK;
        $candidates = implode(' ', array_map('escapeshellarg', [
            '/usr/local/lsws/lsphp'.str_replace('.', '', $version).'/bin/php',
            '/usr/bin/php'.$version,
            '/usr/local/bin/php'.$version,
        ]));
        $shown = escapeshellarg($version);

        return <<<SH
bin=
for candidate in {$candidates}; do
  if [ -x "\$candidate" ]; then bin=\$candidate; break; fi
done
if [ -z "\$bin" ]; then
  echo "[init] PHP "{$shown}" is not in this image; php stays as it is"
  exit 0
fi
if [ -L {$alternative} ]; then
  ln -sfn "\$bin" {$alternative} || echo "[init] could not point {$alternative} at \$bin"
elif [ ! -e {$link} ] && [ ! -L {$link} ]; then
  ln -s "\$bin" {$link} || echo "[init] could not link {$link} to \$bin"
fi
exit 0
SH;
    }

    /** The main domain's version, else the host's default; null when the host has none. */
    public function version(): ?string
    {
        return $this->project->userModel()->getMainDomain()?->getPhpVersion()
            ?? $this->project->system()->php()->defaultPhpVersion();
    }

    /** The boot script for {@see version()}, or null when there is none to point at. */
    public function bootScript(): ?string
    {
        $version = $this->version();

        return $version === null ? null : self::script($version);
    }

    /** Writes the boot script and runs it in the account's container now, as root; a stopped one runs it at boot. */
    public function apply(): void
    {
        $script = $this->bootScript();
        if ($script === null) {
            return;
        }
        $system = $this->project->system();
        $system->filesystem()->filePutContents(
            $system->projectDirPath($this->project->username()).'/entrypoint-init.d/'.self::SCRIPT,
            $script,
        );
        $system->runProcess($this->project->execArgv(['sh', '-c', $script]));
    }
}
