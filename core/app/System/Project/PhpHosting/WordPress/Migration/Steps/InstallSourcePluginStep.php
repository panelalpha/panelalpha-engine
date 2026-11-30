<?php

namespace App\System\Project\PhpHosting\WordPress\Migration\Steps;

use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationStep;
use App\System\Project\PhpHosting\WordPress\Migration\SourceConnection;
use App\System\Project\PhpHosting\WordPress\Migration\SourceRequestAborted;
use App\System\Project\PhpHosting\WordPress\Migration\SourceWordpressClient;
use App\System\Project\PhpHosting\WordPress\Migration\WordpressMigratorZip;
use RuntimeException;

/**
 * Put PanelAlpha Migrator on the source through its own wp-admin. A copy already there is recorded, so the cleanups
 * leave it alone, and used. Otherwise WordPress's plugin installer gets it from the plugin directory, or the pinned
 * release zip, checked by its SHA-256, is uploaded when that fails. The copy must be 1.2.1 or later; then it is
 * activated and its token read from its Migrator page (made there when it has none) and checked.
 */
final class InstallSourcePluginStep implements MigrationStep
{
    public function __construct(
        private SourceConnection $source = new SourceConnection,
        private ?WordpressMigratorZip $zip = null,
    ) {
        $this->zip ??= new WordpressMigratorZip;
    }

    public function name(): string
    {
        return WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN;
    }

    public function run(WordpressMigration $migration): void
    {
        $client = $this->source->admin($migration);

        $installed = $client->hasPlugin(SourceWordpressClient::PLUGIN_SLUG);
        $migration->recordSourcePluginPreinstalled($installed);
        if (! $installed) {
            $this->install($migration, $client);
        }
        self::assertSupportedVersion($client, $installed);
        $client->activatePlugin(SourceWordpressClient::PLUGIN_SLUG);

        $token = $client->migratorToken();
        $migration->storeSourceToken($token);
        $client->assertPluginAcceptsToken($token);

        $migration->markStepCompleted($this->name());
        WordpressMigratorZip::discard($migration->id);
    }

    private function install(WordpressMigration $migration, SourceWordpressClient $client): void
    {
        try {
            $client->installFromDirectory();

            return;
        } catch (SourceRequestAborted $e) {
            throw $e;
        } catch (RuntimeException $directory) {
            $directoryFailure = $directory->getMessage();
        }

        try {
            $client->installPluginFromZip($this->zip->installZipFor($migration->id));
        } catch (SourceRequestAborted $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                'Could not install PanelAlpha Migrator on the source site, neither from the WordPress plugin '
                .'directory ('.$directoryFailure.') nor from its release zip ('.$e->getMessage().')',
                0,
                $e,
            );
        }
    }

    /** Checked before activation, so a release older than the first one the engine works with never runs there. */
    private static function assertSupportedVersion(SourceWordpressClient $client, bool $preinstalled): void
    {
        $version = $client->installedPluginVersion();
        if ($version !== null && version_compare($version, SourceWordpressClient::MIN_PLUGIN_VERSION, '>=')) {
            return;
        }

        $found = $version === null
            ? 'wp-admin on the source site does not show which version of PanelAlpha Migrator is installed'
            : 'PanelAlpha Migrator on the source site is version '.$version;

        throw new RuntimeException(
            $found.', and the import needs '.SourceWordpressClient::MIN_PLUGIN_VERSION.' or later'
            .($preinstalled ? ': update the copy that was already there in wp-admin and resume the import' : '')
        );
    }
}
