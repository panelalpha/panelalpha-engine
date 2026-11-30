<?php

namespace Tests\Integration\WordpressMigration;

use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationCancellation;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationTarget;
use App\System\Project\PhpHosting\WordPress\Migration\SourceCheckFailed;
use App\System\Project\PhpHosting\WordPress\Migration\SourceConnection;
use App\System\Project\PhpHosting\WordPress\Migration\SourceHttpResponse;
use App\System\Project\PhpHosting\WordPress\Migration\SourcePluginOnFailure;
use App\System\Project\PhpHosting\WordPress\Migration\SourceSite;
use App\System\Project\PhpHosting\WordPress\Migration\Steps\InstallSourcePluginStep;
use App\System\Project\PhpHosting\WordPress\Migration\WordpressMigratorZip;
use App\System\Project\PhpHosting\WordPress\Migration\WpAdminHtml;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\RoutedSourceHttpClient;

/**
 * The engine puts PanelAlpha Migrator on the source through WordPress's own plugin installer, or uploads the release zip
 * when the installer cannot get it, checks the copy is 1.2.1 or later before activating it, reads the plugin's token from
 * its Migrator page (made there when it has none), stores it encrypted and proves the plugin accepts it. A copy the
 * source already had is kept with its token and stays on the source when the import fails or is cancelled; a retired
 * wordpress-migrator is left where it is.
 */
class WordpressMigrationInstallSourcePluginTest extends WordpressMigrationTestCase
{
    private const OPERATORS_TOKEN = '77d58fa4553cae2431eb7c310eba82b306ecf39ebd184e484a8aac8e404b1d63';

    private const HOME = 'https://example.com';

    private const API = self::HOME.'/wp-json/panelalpha-migrator/v1/';

    private const INFORMATION = self::HOME.'/wp-admin/plugin-install.php?tab=plugin-information&plugin=panelalpha-migrator';

    private const INSTALL = self::HOME.'/wp-admin/update.php?action=install-plugin&plugin=panelalpha-migrator&_wpnonce=ab12cd34ef';

    private const UPLOAD = self::HOME.'/wp-admin/update.php?action=upload-plugin&overwrite=update-plugin';

    private const DELETE = self::HOME.'/wp-admin/admin-ajax.php';

    private const PAGE = self::HOME.'/wp-admin/admin.php?page=panelalpha-migrator';

    private string $pluginState = 'none';

    private ?string $pluginToken = null;

    private ?string $shownVersion = '1.2.2';

    private string $retiredState = 'none';

    private bool $directoryOffered = true;

    private bool $directoryInstalls = true;

    private bool $uploadRefused = false;

    private bool $activationRefused = false;

    private bool $pageWithoutData = false;

    private bool $tokenRefused = false;

    /** @var list<string> */
    private array $madeTokens = [];

    private int $zipDownloads = 0;

    public function test_a_source_without_the_plugin_gets_it_from_the_directory_and_a_token_stored_encrypted(): void
    {
        $http = $this->source();
        $migration = $this->migration();

        $this->step($http)->run($migration);

        $token = $migration->fresh()->secretsForWorker()['source_token'];
        $this->assertSame($this->madeTokens, [$token]);
        $this->assertSame('active', $this->pluginState);
        $this->assertSame(1, $http->count('GET', self::INSTALL));
        $this->assertSame(0, $http->count('POST', self::UPLOAD));
        $this->assertSame(0, $this->zipDownloads, 'the release zip is only fetched when the directory fails');
        $this->assertSame('rest1', $this->lastCallTo($http, self::API.'token/generate-and-save')['headers']['X-WP-Nonce'] ?? null);
        $this->assertSame($token, $this->lastCallTo($http, self::API.'list-migrations')['headers']['X-Migrator-Token'] ?? null);
        $this->assertNotSame($token, DB::table('wordpress_migrations')->where('id', $migration->id)->value('source_token'));
        $this->assertFalse($migration->fresh()->source_plugin_preinstalled);
        $this->assertSame(WordpressMigration::STEP_STATUS_COMPLETED, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN));
        $this->assertStringNotContainsString((string) $token, (string) json_encode($migration->fresh()->toStatusArray()));
    }

    public function test_a_token_the_plugin_already_has_is_used_and_kept(): void
    {
        $this->pluginState = 'active';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $http = $this->source();
        $migration = $this->migration();

        $this->step($http)->run($migration);

        $this->assertSame(self::OPERATORS_TOKEN, $migration->fresh()->secretsForWorker()['source_token']);
        $this->assertSame([], $this->madeTokens);
        $this->assertSame(self::OPERATORS_TOKEN, $this->pluginToken);
    }

    public function test_a_copy_already_on_the_source_is_activated_kept_and_recorded_as_the_operators(): void
    {
        $this->pluginState = 'inactive';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $http = $this->source();
        $migration = $this->migration();

        $this->step($http)->run($migration);

        $this->assertSame(0, $http->count('GET', self::INFORMATION));
        $this->assertSame(0, $http->count('POST', self::UPLOAD));
        $this->assertSame('active', $this->pluginState);
        $this->assertTrue($migration->fresh()->source_plugin_preinstalled);
    }

    public function test_a_plugin_the_source_did_not_have_is_recorded_as_the_imports_own_and_stays_so(): void
    {
        $http = $this->source();
        $migration = $this->migration();

        $this->step($http)->run($migration);
        $this->step($http)->run($migration->fresh());

        $this->assertSame(1, $http->count('GET', self::INSTALL), 'a rerun finds the import\'s own copy');
        $this->assertFalse($migration->fresh()->source_plugin_preinstalled);
        $this->assertCount(1, $this->madeTokens);
    }

    public function test_the_release_zip_is_uploaded_when_the_installer_offers_no_install(): void
    {
        $this->directoryOffered = false;
        $http = $this->source();
        $migration = $this->migration();

        $this->step($http)->run($migration);

        $this->assertSame(0, $http->count('GET', self::INSTALL));
        $this->assertSame(1, $http->count('POST', self::UPLOAD));
        $this->assertSame(1, $this->zipDownloads);
        $this->assertSame('active', $this->pluginState);
        $this->assertSame(WordpressMigration::STEP_STATUS_COMPLETED, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN));
    }

    public function test_the_release_zip_is_uploaded_when_the_directory_install_fails(): void
    {
        $this->directoryInstalls = false;
        $http = $this->source();

        $this->step($http)->run($this->migration());

        $this->assertSame(1, $http->count('GET', self::INSTALL));
        $this->assertSame(1, $http->count('POST', self::UPLOAD));
        $this->assertSame('active', $this->pluginState);
    }

    public function test_an_install_that_fails_both_ways_names_both_reasons(): void
    {
        $this->directoryInstalls = false;
        $this->uploadRefused = true;
        $migration = $this->migration();

        try {
            $this->step($this->source())->run($migration);
            $this->fail('Expected the plugin not to be installed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not leave PanelAlpha Migrator installed: Error: Download failed.', $e->getMessage());
            $this->assertStringContainsString('Sorry, you are not allowed to install plugins on this site.', $e->getMessage());
        }

        $this->assertSame(WordpressMigration::STEP_STATUS_PENDING, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN));
    }

    public function test_a_retired_plugin_on_the_source_is_left_where_it_is(): void
    {
        $this->retiredState = 'inactive';
        $http = $this->source();

        $this->step($http)->run($this->migration());

        $this->assertSame('inactive', $this->retiredState);
        $this->assertSame(0, $this->deletes($http, 'wordpress-migrator'));
        $this->assertSame('active', $this->pluginState);
    }

    public function test_a_release_older_than_1_2_1_the_import_installed_is_never_activated_and_goes_again(): void
    {
        $this->shownVersion = '1.2.0';
        $http = $this->source();
        $migration = $this->migration();

        $this->failAt(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, fn () => $this->step($http)->run($migration), $migration, $http);

        $message = (string) collect($migration->fresh()->step_log)->firstWhere('status', WordpressMigration::STEP_STATUS_FAILED)['message'];
        $this->assertSame(0, $http->count('POST', self::HOME.'/wp-admin/plugins.php?action=activate&plugin=panelalpha-migrator/panelalpha-migrator.php&_wpnonce=a1'));
        $this->assertSame(1, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame('none', $this->pluginState);
        $this->assertSame([], $this->madeTokens);
        $this->assertStringContainsString('Removed the migrator plugin', $message);
    }

    public function test_an_older_copy_the_source_already_had_is_kept_and_named(): void
    {
        $this->pluginState = 'inactive';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $this->shownVersion = '1.2.1-beta';
        $migration = $this->migration();

        try {
            $this->step($this->source())->run($migration);
            $this->fail('Expected the old copy to stop the step');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'PanelAlpha Migrator on the source site is version 1.2.1-beta, and the import needs 1.2.1 or later: '
                .'update the copy that was already there in wp-admin and resume the import',
                $e->getMessage(),
            );
        }

        $this->assertSame('inactive', $this->pluginState);
        $this->assertTrue($migration->fresh()->source_plugin_preinstalled);
    }

    public function test_a_copy_whose_version_wp_admin_does_not_show_is_not_activated(): void
    {
        $this->shownVersion = null;
        $migration = $this->migration();

        try {
            $this->step($this->source())->run($migration);
            $this->fail('Expected the unknown version to stop the step');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'wp-admin on the source site does not show which version of PanelAlpha Migrator is installed, and the import needs 1.2.1 or later',
                $e->getMessage(),
            );
        }

        $this->assertSame('inactive', $this->pluginState);
    }

    public function test_the_version_row_is_read_from_real_wordpress_markup(): void
    {
        $page = '<html><body><table>'
            .'<tr class="inactive update" data-slug="panelalpha-migrator" data-plugin="panelalpha-migrator/panelalpha-migrator.php">'
            .'<td><div class="inactive second plugin-version-author-uri">Version 1.2.2 | By <a href="#">PanelAlpha</a> | <a href="#">View details</a></div></td></tr>'
            .'<tr class="plugin-update-tr inactive" data-plugin="panelalpha-migrator/panelalpha-migrator.php">'
            .'<td colspan="3"><div class="update-message">There is a new version available.</div></td></tr>'
            .'<tr class="active" data-slug="other-plugin" data-plugin="other-plugin/other-plugin.php">'
            .'<td><div class="active second plugin-version-author-uri">Versión 1.2.1-beta | Por <a href="#">Someone</a></div></td></tr>'
            .'<tr class="inactive" data-slug="ten-up" data-plugin="ten-up/ten-up.php">'
            .'<td><div class="inactive second plugin-version-author-uri">By 10up | View details</div></td></tr>'
            .'</table></body></html>';

        $this->assertSame(
            ['panelalpha-migrator' => '1.2.2', 'other-plugin' => '1.2.1-beta'],
            WpAdminHtml::pluginVersions($page),
        );
    }

    public function test_a_plugin_that_refuses_its_own_token_fails_the_step(): void
    {
        $this->tokenRefused = true;
        $migration = $this->migration();

        try {
            $this->step($this->source())->run($migration);
            $this->fail('Expected the plugin to refuse the token');
        } catch (SourceCheckFailed $e) {
            $this->assertSame(SourceCheckFailed::UNAUTHORIZED, $e->errorType());
        }

        $this->assertSame(WordpressMigration::STEP_STATUS_PENDING, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN));
    }

    public function test_a_migrator_page_without_its_script_data_fails_the_step(): void
    {
        $this->pageWithoutData = true;
        $migration = $this->migration();

        try {
            $this->step($this->source())->run($migration);
            $this->fail('Expected the step to stop');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('shows neither a token nor the REST nonce', $e->getMessage());
        }

        $this->assertSame([], $this->madeTokens);
    }

    public function test_a_copy_already_there_is_kept_when_the_activation_fails(): void
    {
        $this->pluginState = 'inactive';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $this->activationRefused = true;
        $http = $this->source();
        $migration = $this->migration();

        $this->failAt(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, fn () => $this->step($http)->run($migration), $migration, $http);

        $this->assertSame(0, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame('inactive', $this->pluginState);
    }

    public function test_a_copy_already_there_survives_a_run_that_fails_later(): void
    {
        $this->pluginState = 'inactive';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $http = $this->source();
        $migration = $this->migration();
        $this->step($http)->run($migration);

        $this->failAt(WordpressMigration::STEP_MIGRATE_FILES, static fn () => throw new RuntimeException('transfer broke'), $migration->fresh(), $http);

        $this->assertOperatorsCopyKept($http);
        $this->assertSame(WordpressMigration::STEP_STATUS_COMPLETED, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN), 'resume goes on with the plugin still there');
    }

    public function test_a_plugin_the_import_installed_is_removed_when_the_run_fails_later(): void
    {
        $http = $this->source();
        $migration = $this->migration();
        $this->step($http)->run($migration);

        $this->failAt(WordpressMigration::STEP_MIGRATE_FILES, static fn () => throw new RuntimeException('transfer broke'), $migration->fresh(), $http);

        $this->assertSame(1, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame('none', $this->pluginState);
        $this->assertSame(WordpressMigration::STEP_STATUS_PENDING, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN), 'resume installs it again');
    }

    public function test_a_plugin_the_import_installed_is_removed_when_its_activation_fails(): void
    {
        $this->activationRefused = true;
        $http = $this->source();
        $migration = $this->migration();

        $this->failAt(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, fn () => $this->step($http)->run($migration), $migration, $http);

        $this->assertSame(1, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame('none', $this->pluginState);
        $this->assertStringContainsString('Removed the migrator plugin', implode(' ', array_column($migration->fresh()->step_log, 'message')));
    }

    public function test_an_install_that_placed_nothing_fails_once_and_leaves_the_steps_as_they_were(): void
    {
        $this->directoryOffered = false;
        $this->uploadRefused = true;
        $http = $this->source();
        $migration = $this->migration();

        $this->failAt(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, fn () => $this->step($http)->run($migration), $migration, $http);

        $this->assertFalse($migration->fresh()->source_plugin_preinstalled);
        $this->assertSame(0, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame(WordpressMigration::STEP_STATUS_FAILED, $migration->fresh()->stepStatus(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN));
        $this->assertStringNotContainsString('Removed the migrator plugin', implode(' ', array_column($migration->fresh()->step_log, 'message')));
    }

    public function test_a_cancel_leaves_a_copy_the_source_already_had(): void
    {
        $this->pluginState = 'active';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $this->tokenRefused = true;
        $http = $this->source();
        $migration = $this->migration();
        $this->failAt(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN, fn () => $this->step($http)->run($migration), $migration, $http);

        $this->cancel($migration->fresh(), $http);

        $this->assertOperatorsCopyKept($http);
        $this->assertSame(WordpressMigration::STATUS_CANCELLED, $migration->fresh()->status);
    }

    public function test_a_cancel_removes_the_plugin_the_import_installed(): void
    {
        $http = $this->source();
        $migration = $this->migration();
        $this->step($http)->run($migration);

        $this->cancel($migration->fresh(), $http);

        $this->assertSame(1, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame('none', $this->pluginState);
    }

    public function test_a_cancel_after_an_install_that_never_looked_leaves_the_source_alone(): void
    {
        $this->pluginState = 'active';
        $this->pluginToken = self::OPERATORS_TOKEN;
        $http = $this->source();
        $migration = $this->migration();
        $migration->markStepFailed(WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN);

        $this->cancel($migration->fresh(), $http);

        $this->assertNull($migration->fresh()->source_plugin_preinstalled);
        $this->assertOperatorsCopyKept($http);
    }

    private function step(RoutedSourceHttpClient $http): InstallSourcePluginStep
    {
        return new InstallSourcePluginStep(new SourceConnection(fn () => $http), $this->zip());
    }

    private function migration(): WordpressMigration
    {
        $migration = WordpressMigration::start(
            sourceUrl: self::HOME,
            username: 'admin',
            password: 'secret',
            target: MigrationTarget::newProject('example.com', null),
        );
        $migration->storeResolvedSource(self::HOME, self::HOME.'/wp-login.php', SourceSite::REST_WP_JSON);

        return $migration->fresh();
    }

    private function source(): RoutedSourceHttpClient
    {
        $plugin = 'plugin=panelalpha-migrator/panelalpha-migrator.php';

        return (new RoutedSourceHttpClient)
            ->on('POST', self::HOME.'/wp-login.php', new SourceHttpResponse('ok', 200))
            ->on('GET', self::HOME.'/wp-admin', RoutedSourceHttpClient::admin())
            ->on('POST', self::HOME.'/wp-admin/plugins.php', fn (): SourceHttpResponse => $this->pluginList())
            ->on('GET', self::INFORMATION, fn (): SourceHttpResponse => $this->informationPage())
            ->on('GET', self::INSTALL, fn (): SourceHttpResponse => $this->directoryInstall())
            ->on('GET', self::HOME.'/wp-admin/plugin-install.php?tab=upload', new SourceHttpResponse('<input name="_wpnonce" value="up1">', 200))
            ->on('POST', self::UPLOAD, fn (): SourceHttpResponse => $this->upload())
            ->on('POST', self::HOME.'/wp-admin/plugins.php?action=activate&'.$plugin.'&_wpnonce=a1', fn (): SourceHttpResponse => $this->moveTo($this->activationRefused ? $this->pluginState : 'active'))
            ->on('POST', self::HOME.'/wp-admin/plugins.php?action=deactivate&'.$plugin.'&_wpnonce=d1', fn (): SourceHttpResponse => $this->moveTo('inactive'))
            ->on('POST', self::DELETE, fn (array $headers, ?string $body): SourceHttpResponse => $this->deleteAnswer((string) $body))
            ->on('GET', self::PAGE, fn (): SourceHttpResponse => $this->migratorPage())
            ->on('POST', self::API.'token/generate-and-save', fn (array $headers): SourceHttpResponse => $this->makeToken($headers))
            ->on('GET', self::API.'list-migrations', fn (array $headers): SourceHttpResponse => ! $this->tokenRefused
                && $this->pluginToken !== null && ($headers['X-Migrator-Token'] ?? null) === $this->pluginToken
                ? new SourceHttpResponse('{"success":true,"migrations":[]}', 200)
                : RoutedSourceHttpClient::restError(401, 'rest_forbidden'));
    }

    private function informationPage(): SourceHttpResponse
    {
        return new SourceHttpResponse($this->directoryOffered
            ? '<html><a data-slug="panelalpha-migrator" id="plugin_install_from_iframe" class="button button-primary right" '
                .'href="'.self::HOME.'/wp-admin/update.php?action=install-plugin&#038;plugin=panelalpha-migrator&#038;_wpnonce=ab12cd34ef" '
                .'target="_parent">Install Now</a></html>'
            : '<html><body id="error-page"><div class="wp-die-message">An unexpected error occurred.</div></body></html>', 200);
    }

    private function directoryInstall(): SourceHttpResponse
    {
        if (! $this->directoryInstalls) {
            return new SourceHttpResponse('<div class="wrap"><p>Downloading installation package&#8230;</p>'
                .'<p><strong>Error:</strong> Download failed. Could not resolve host: downloads.wordpress.org</p></div>', 200);
        }

        return $this->installed();
    }

    private function upload(): SourceHttpResponse
    {
        if ($this->uploadRefused) {
            return new SourceHttpResponse(
                '<div class="error"><p>Sorry, you are not allowed to install plugins on this site.</p></div>',
                200,
            );
        }

        return $this->installed();
    }

    private function installed(): SourceHttpResponse
    {
        $this->pluginState = $this->pluginState === 'none' ? 'inactive' : $this->pluginState;

        return new SourceHttpResponse('<html>Plugin installed successfully.</html>', 200);
    }

    private function migratorPage(): SourceHttpResponse
    {
        if ($this->pageWithoutData || $this->pluginState !== 'active') {
            return new SourceHttpResponse('<html>Sorry, you are not allowed to access this page.</html>', 200);
        }

        $data = json_encode(['restUrl' => self::HOME.'/wp-json/panelalpha-migrator/v1', 'nonce' => 'rest1', 'token' => $this->pluginToken ?? '', 'i18n' => ['error' => 'An error occurred']]);

        return new SourceHttpResponse(
            "<html><script id=\"panelalpha-migrator-admin-js-extra\">\nvar panelalphaMigrator = {$data};\n</script></html>",
            200,
        );
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function makeToken(array $headers): SourceHttpResponse
    {
        if (($headers['X-WP-Nonce'] ?? null) !== 'rest1') {
            return RoutedSourceHttpClient::restError(403, 'rest_cookie_invalid_nonce');
        }
        $this->pluginToken = bin2hex(random_bytes(32));
        $this->madeTokens[] = $this->pluginToken;

        return new SourceHttpResponse((string) json_encode(['success' => true, 'token' => $this->pluginToken]), 200);
    }

    private function deleteAnswer(string $body): SourceHttpResponse
    {
        if (str_contains($body, 'slug=wordpress-migrator')) {
            return $this->retireTo('none');
        }

        $this->pluginToken = null;

        return $this->moveTo('none');
    }

    private function pluginList(): SourceHttpResponse
    {
        return new SourceHttpResponse('<html><script>var s={"_ajax_nonce":"n0nce42"};</script><table>'
            .self::row('panelalpha-migrator', $this->pluginState, '1', $this->shownVersion)
            .self::row('wordpress-migrator', $this->retiredState, '2', '1.1.4').'</table></html>', 200);
    }

    /** A plugins-page row: its activate or deactivate link and the version line wp-admin prints under it. */
    private static function row(string $slug, string $state, string $nonce, ?string $version): string
    {
        $plugin = 'plugin='.$slug.'%2F'.$slug.'.php';
        $link = match ($state) {
            'active' => '<a href="plugins.php?action=deactivate&amp;'.$plugin.'&amp;_wpnonce=d'.$nonce.'">Deactivate</a>',
            'inactive' => '<a href="plugins.php?action=activate&amp;'.$plugin.'&amp;_wpnonce=a'.$nonce.'">Activate</a>',
            default => null,
        };
        if ($link === null) {
            return '';
        }
        $byline = $version === null ? 'By PanelAlpha' : 'Version '.$version.' | By PanelAlpha';

        return '<tr class="'.$state.'" data-slug="'.$slug.'" data-plugin="'.$slug.'/'.$slug.'.php"><td>'.$link.'</td>'
            .'<td><div class="second plugin-version-author-uri">'.$byline.'</div></td></tr>';
    }

    /** What the run does when a step fails: the step marked failed, then the source plugin's cleanup. */
    private function failAt(string $step, callable $work, WordpressMigration $migration, RoutedSourceHttpClient $http): void
    {
        try {
            $work();
            $this->fail("Expected {$step} to fail");
        } catch (RuntimeException) {
        }
        $migration->markStepFailed($step);
        (new SourcePluginOnFailure(new SourceConnection(fn () => $http)))->afterFailure($migration->fresh(), $step);
    }

    private function cancel(WordpressMigration $migration, RoutedSourceHttpClient $http): void
    {
        (new MigrationCancellation(new SourceConnection(fn () => $http), remover: new RecordingSiteRemover))->run($migration->requestCancel());
    }

    private function assertOperatorsCopyKept(RoutedSourceHttpClient $http): void
    {
        $this->assertSame(0, $this->deletes($http, 'panelalpha-migrator'));
        $this->assertSame('active', $this->pluginState);
        $this->assertSame(self::OPERATORS_TOKEN, $this->pluginToken);
    }

    private function deletes(RoutedSourceHttpClient $http, string $slug): int
    {
        return count(array_filter(
            $http->calls,
            static fn (array $call): bool => $call['method'] === 'POST' && $call['url'] === self::DELETE
                && str_contains((string) $call['body'], 'slug='.$slug.'&'),
        ));
    }

    private function moveTo(string $state): SourceHttpResponse
    {
        $this->pluginState = $state;

        return new SourceHttpResponse('<html></html>', 200);
    }

    private function retireTo(string $state): SourceHttpResponse
    {
        $this->retiredState = $state;

        return new SourceHttpResponse('<html></html>', 200);
    }

    /**
     * @return array{method: string, url: string, body: ?string, headers: array<string, string>}
     */
    private function lastCallTo(RoutedSourceHttpClient $http, string $url): array
    {
        $calls = array_values(array_filter($http->calls, static fn (array $call): bool => $call['url'] === $url));
        $this->assertNotSame([], $calls);

        return end($calls);
    }

    private function zip(): WordpressMigratorZip
    {
        $test = $this;

        return new class($test) extends WordpressMigratorZip
        {
            public function __construct(private WordpressMigrationInstallSourcePluginTest $test) {}

            public function installZipFor(int $migrationId, ?string $releaseUrl = null): string
            {
                return $this->test->releaseZip();
            }
        };
    }

    public function releaseZip(): string
    {
        $this->zipDownloads++;
        $path = sys_get_temp_dir().'/wp-migrator-test-'.bin2hex(random_bytes(4)).'.zip';
        file_put_contents($path, 'PK');

        return $path;
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob(sys_get_temp_dir().'/wp-migrator-test-*.zip') ?: []);
        parent::tearDown();
    }
}
