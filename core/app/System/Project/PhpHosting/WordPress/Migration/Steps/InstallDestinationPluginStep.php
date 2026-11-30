<?php

namespace App\System\Project\PhpHosting\WordPress\Migration\Steps;

use App\Models\Domain;
use App\Models\User;
use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration\AccountFileCopy;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationStep;
use App\System\Project\PhpHosting\WordPress\Migration\MigratorDestinationConfig;
use App\System\Project\PhpHosting\WordPress\Migration\SourceUrl;
use App\System\Project\PhpHosting\WordPress\Migration\SourceWordpressClient;
use App\System\Project\PhpHosting\WordPress\Migration\WordpressMigratorZip;
use App\System\Project\PhpHosting\WordPress\WordPress;
use RuntimeException;

/**
 * Step 3: install and activate PanelAlpha Migrator at the pinned version from the WordPress plugin directory, or from the
 * pinned release zip staged under the account home when the directory cannot be reached; the retired wordpress-migrator
 * goes first. This migration's own token, which is stored, reaches the plugin through its one-time setup file.
 */
final class InstallDestinationPluginStep implements MigrationStep
{
    public function __construct(
        private ?WordpressMigratorZip $zip = null,
        private ?AccountFileCopy $files = null,
    ) {
        $this->zip ??= new WordpressMigratorZip;
        $this->files ??= new AccountFileCopy;
    }

    /** The release the destination gets from the WordPress plugin directory. */
    public static function pinnedVersion(): string
    {
        return (string) config('services.wordpress_migrator.version');
    }

    /**
     * Copy the plugin zip where WP-CLI, running as the account, can read it: in a subdirectory, since place()
     * opens its parent to 0755 and ~/.panelalpha must stay 0700 and the account's.
     */
    public function stageZip(string $zipPath, string $home, string $chown, string $migrationId): string
    {
        $this->files->ensureDirectory($home.'/.panelalpha', $home, $chown, '0700');
        $staged = $home.'/.panelalpha/'.SourceWordpressClient::PLUGIN_SLUG.'/'.$migrationId.'.zip';
        $this->files->place($zipPath, $staged, $home, $chown);

        return $staged;
    }

    public function name(): string
    {
        return WordpressMigration::STEP_INSTALL_DESTINATION_PLUGIN;
    }

    public function run(WordpressMigration $migration): void
    {
        $label = $this->targetLabel($migration);
        $domain = $this->targetDomain($label);
        $user = $this->domainUser($domain, $label);
        $chown = $this->accountChown($user);

        $home = rtrim($user->project()->homeDirPath(), '/');
        $path = $this->installPath($migration, $home.$domain->getDocumentRoot());

        $wp = WordPress::for($user, $path);
        $this->removeRetiredPlugin($wp);
        $this->install($migration, $wp, $home, $chown);

        $token = MigratorDestinationConfig::tokenFor($migration->secretsForWorker()['migrator_token']);
        $this->handOverToken($wp, $token, $path.'/wp-content/'.MigratorDestinationConfig::SETUP_FILE, $home, $chown);

        $migration->storeMigratorToken($token);
        $migration->markStepCompleted($this->name());
    }

    private function targetLabel(WordpressMigration $migration): string
    {
        $label = $migration->target_label;
        if (! is_string($label) || $label === '') {
            throw new RuntimeException(
                'Cannot install destination plugin: target_label is missing.'
            );
        }

        return $label;
    }

    private function targetDomain(string $label): Domain
    {
        $domain = Domain::findByName($label);
        if ($domain === null) {
            throw new RuntimeException("Domain '{$label}' not found for destination plugin install.");
        }

        return $domain;
    }

    private function domainUser(Domain $domain, string $label): User
    {
        $user = $domain->user;
        if (! $user instanceof User) {
            throw new RuntimeException("No user for domain '{$label}'.");
        }

        return $user;
    }

    private function accountChown(User $user): string
    {
        $chown = $user->getChownString();
        if ($chown === null || $chown === '') {
            throw new RuntimeException("No UID/GID for project '{$user->username}'.");
        }

        return $chown;
    }

    /** The document root, or the subdirectory of it the source site was installed in. */
    private function installPath(WordpressMigration $migration, string $docRoot): string
    {
        $subdir = SourceUrl::installSubdirectory($migration->source_url);

        return $subdir === '' ? $docRoot : $docRoot.'/'.$subdir;
    }

    /** The retired wordpress-migrator shares wp-content/migrations with PanelAlpha Migrator, so it must not stay. */
    private function removeRetiredPlugin(WordPress $wp): void
    {
        if ($wp->plugins()->isInstalled(SourceWordpressClient::RETIRED_PLUGIN_SLUG)['installed']) {
            $wp->plugins()->delete(SourceWordpressClient::RETIRED_PLUGIN_SLUG);
        }
    }

    /**
     * The pinned version from the WordPress plugin directory, else the pinned release zip; --force puts the pinned
     * release over any copy a resumed run finds.
     */
    private function install(WordpressMigration $migration, WordPress $wp, string $home, string $chown): void
    {
        try {
            $wp->plugins()->install(SourceWordpressClient::PLUGIN_SLUG, force: true, version: self::pinnedVersion(), activate: true);

            return;
        } catch (RuntimeException $directory) {
            $directoryFailure = $directory->getMessage();
        }

        try {
            $this->installFromReleaseZip($migration, $wp, $home, $chown);
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                'Could not install PanelAlpha Migrator '.self::pinnedVersion().' on the new site, neither from the '
                .'WordPress plugin directory ('.$directoryFailure.') nor from its release zip ('.$e->getMessage().')',
                0,
                $e,
            );
        }
    }

    private function installFromReleaseZip(WordpressMigration $migration, WordPress $wp, string $home, string $chown): void
    {
        $zipPath = $this->zip->installZipFor($migration->id);
        if (! is_file($zipPath)) {
            throw new RuntimeException('Migrator install zip is missing after download/repack.');
        }

        $staged = $this->stageZip($zipPath, $home, $chown, (string) $migration->id);
        try {
            $wp->plugins()->install($staged, force: true, activate: true);
        } finally {
            $this->files->remove($staged, $home, $chown);
        }
    }

    /**
     * Write the setup file, then read the token back through WP-CLI with the plugins loaded, which is when the plugin
     * imports and deletes the file. A file it did not import is removed, so no token stays on disk.
     */
    private function handOverToken(WordPress $wp, string $token, string $setupPath, string $home, string $chown): void
    {
        $this->writeSetupFile(MigratorDestinationConfig::setupFileBody($token), $setupPath, $home, $chown);
        try {
            $stored = trim($wp->cli()->runOrFail(['eval', MigratorDestinationConfig::storedTokenHashCode()])['stdout']);
        } finally {
            $this->files->remove($setupPath, $home, $chown);
        }

        if (! hash_equals(hash('sha256', $token), $stored)) {
            throw new RuntimeException(
                'PanelAlpha Migrator on the new site did not take this import\'s token from wp-content/'
                .MigratorDestinationConfig::SETUP_FILE.'. Check that the plugin is active and that wp-content is '
                .'writable by the project.'
            );
        }
    }

    private function writeSetupFile(string $body, string $setupPath, string $home, string $chown): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wp-migrator-setup-');
        if ($tmp === false) {
            throw new RuntimeException('Could not write the temporary migrator setup file.');
        }
        try {
            if (file_put_contents($tmp, $body) === false) {
                throw new RuntimeException('Could not write the temporary migrator setup file.');
            }
            $this->files->place($tmp, $setupPath, $home, $chown);
        } finally {
            @unlink($tmp);
        }
    }
}
