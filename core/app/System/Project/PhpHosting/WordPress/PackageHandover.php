<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Lib\Project\ArchiveDrop;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\Migration\AccountFileCopy;
use RuntimeException;

/**
 * A package ZIP put, as the account, where WP-CLI reads it: on PHP hosting below ~/.panelalpha, which stays the
 * account's alone; in the project's own containers in a dot folder of the checkout, which the engine's WordPress
 * mounts at /var/www/html and serves no dot path of.
 */
final class PackageHandover
{
    private const PRIVATE_DIR = '/.panelalpha';

    private const PHP_HOSTING_DIR = self::PRIVATE_DIR.'/wp-packages';

    private const CHECKOUT_DIR = '.panelalpha-wp-packages';

    public function __construct(
        private User $user,
        private bool $inContainer,
        private ?AccountFileCopy $files = null,
    ) {
        $this->files ??= new AccountFileCopy;
    }

    /** @return array{host: string, cli: string} the staged file as the engine and as WP-CLI see it */
    public function put(string $localZip): array
    {
        $name = bin2hex(random_bytes(12)).'.zip';
        $home = $this->home();
        if ($this->inContainer) {
            $host = $home.ArchiveDrop::PROJECT_DIR.'/'.self::CHECKOUT_DIR.'/'.$name;
            $cli = WpCli::CONTAINER_PROJECT_DIR.'/'.self::CHECKOUT_DIR.'/'.$name;
        } else {
            $this->files->ensureDirectory($home.self::PRIVATE_DIR, $home, $this->chown(), '0700');
            $host = $cli = $home.self::PHP_HOSTING_DIR.'/'.$name;
        }
        $this->files->place($localZip, $host, $home, $this->chown());

        return ['host' => $host, 'cli' => $cli];
    }

    public function remove(string $host): void
    {
        $this->files->remove($host, $this->home(), $this->chown());
    }

    private function home(): string
    {
        return rtrim($this->user->project()->homeDirPath(), '/');
    }

    private function chown(): string
    {
        return $this->user->getChownString()
            ?? throw new RuntimeException("No UID/GID for project '{$this->user->username}'.");
    }
}
