<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Maintenance;
use App\System\Project\PhpHosting\WordPress\Plugins;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract for named plugin operations: status-equivalent outcomes (resource
 * body vs thrown WordPressException), and the WP-CLI argv the runner received
 * including the resolved --path.
 */
class PluginsTest extends TestCase
{
    private const MUST_USE_LIST = '[{"name":"panelalpha-app","status":"must-use","version":""}]';

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_list_returns_decoded_plugins_and_passes_default_path(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner(
            $captured,
            result: [
                'exit_code' => 0,
                'stdout' => '[{"name":"hello-dolly","status":"inactive","version":"1.7"}]',
                'stderr' => '',
            ],
        );

        $data = $plugins->list();

        $this->assertSame(
            ['plugin', 'list', '--format=json', '--path=/home/alice/example.test/public_html'],
            $captured
        );
        $this->assertSame(
            [['name' => 'hello-dolly', 'status' => 'inactive', 'version' => '1.7']],
            $data
        );
    }

    public function test_list_with_explicit_path(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner($captured, path: '/home/alice/other.test/public_html');

        $plugins->list();

        $this->assertSame(
            ['plugin', 'list', '--format=json', '--path=/home/alice/other.test/public_html'],
            $captured
        );
    }

    public function test_install_passes_slug_and_optional_force(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner(
            $captured,
            result: ['exit_code' => 0, 'stdout' => "Success: Installed 1 of 1 plugins.\n", 'stderr' => ''],
        );

        $body = $plugins->install('hello-dolly', force: true);

        $this->assertSame(
            ['plugin', 'install', 'hello-dolly', '--force', '--path=/home/alice/example.test/public_html'],
            $captured
        );
        $this->assertSame('hello-dolly', $body['plugin']);
        $this->assertSame('Success: Installed 1 of 1 plugins.', $body['message']);
    }

    public function test_install_without_force_omits_force_flag(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner($captured);

        $plugins->install('akismet');

        $this->assertSame(
            ['plugin', 'install', 'akismet', '--path=/home/alice/example.test/public_html'],
            $captured
        );
    }

    public function test_activate_deactivate_update_pass_slug(): void
    {
        foreach (
            [
                'activate' => ['plugin', 'activate', 'hello-dolly'],
                'deactivate' => ['plugin', 'deactivate', 'hello-dolly'],
                'update' => ['plugin', 'update', 'hello-dolly'],
            ] as $method => $prefix
        ) {
            $captured = [];
            $plugins = $this->pluginsWithFakeRunner(
                $captured,
                result: ['exit_code' => 0, 'stdout' => 'ok', 'stderr' => ''],
            );

            $body = $plugins->{$method}('hello-dolly');

            $this->assertSame(
                [...$prefix, '--path=/home/alice/example.test/public_html'],
                $captured,
                $method
            );
            $this->assertSame(['plugin' => 'hello-dolly', 'message' => 'ok'], $body, $method);
        }
    }

    /** WordPress's upgrader deletes .maintenance when the update ends; a maintenance mode the customer turned on is put back. */
    public function test_update_puts_back_a_maintenance_mode_the_upgrader_ended(): void
    {
        $captured = [];
        $maintenance = [];
        $plugins = $this->pluginsWithFakeRunner(
            $captured,
            result: ['exit_code' => 0, 'stdout' => 'Success: Updated 1 of 1 plugins.', 'stderr' => ''],
            maintenance: $maintenance,
            maintenanceOn: [true, false, true],
        );

        $body = $plugins->update('akismet');

        $this->assertSame(['plugin' => 'akismet', 'message' => 'Success: Updated 1 of 1 plugins.'], $body);
        $this->assertSame(['plugin', 'update', 'akismet', '--exec='.Maintenance::keepPinnedCode(), '--path=/home/alice/example.test/public_html'], $captured);
        $this->assertSame(
            [['maintenance-mode', 'is-active'], ['maintenance-mode', 'is-active'], ['maintenance-mode', 'activate'], ['eval', Maintenance::pinCode()], ['maintenance-mode', 'is-active']],
            array_map(fn (array $args): array => array_slice($args, 0, -1), $maintenance),
        );
    }

    public function test_update_with_maintenance_mode_off_only_reads_it(): void
    {
        $captured = [];
        $maintenance = [];
        $plugins = $this->pluginsWithFakeRunner($captured, maintenance: $maintenance);

        $plugins->update('akismet');

        $this->assertSame([['maintenance-mode', 'is-active', '--path=/home/alice/example.test/public_html']], $maintenance);
    }

    /**
     * `plugin delete` removes the files and nothing else: an active page-cache plugin
     * keeps its dropin and its `WP_CACHE`, and its uninstall never runs. WordPress's
     * own Delete deactivates the plugin and runs its uninstall before the files go,
     * which is what `plugin uninstall --deactivate` does in one call.
     */
    public function test_delete_deactivates_and_uninstalls_before_the_files_go(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner(
            $captured,
            result: [
                'exit_code' => 0,
                'stdout' => "Plugin 'wp-super-cache' deactivated.\nUninstalled and deleted 'wp-super-cache' plugin.\nSuccess: Uninstalled 1 of 1 plugins.\n",
                'stderr' => '',
            ],
        );

        $body = $plugins->delete('wp-super-cache');

        $this->assertSame(
            ['plugin', 'uninstall', 'wp-super-cache', '--deactivate', '--path=/home/alice/example.test/public_html'],
            $captured
        );
        $this->assertSame('wp-super-cache', $body['plugin']);
        $this->assertSame(
            "Plugin 'wp-super-cache' deactivated.\nUninstalled and deleted 'wp-super-cache' plugin.\nSuccess: Uninstalled 1 of 1 plugins.",
            $body['message']
        );
    }

    /**
     * `plugin uninstall` answers exit 1 for a slug it cannot find, where `plugin delete`
     * answered "already deleted" and exit 0; a DELETE stays idempotent.
     */
    public function test_delete_of_a_slug_that_is_not_installed_answers_that_nothing_was_deleted(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 1, 'stdout' => "Warning: The 'gone' plugin could not be found.\n", 'stderr' => "Error: No plugins uninstalled.\n"],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
        ]);

        $body = $plugins->delete('gone');

        $this->assertSame(
            ['plugin', 'is-installed', 'gone', '--skip-plugins', '--skip-themes', '--path=/home/alice/example.test/public_html'],
            $calls[1]
        );
        $this->assertSame(
            ['plugin' => 'gone', 'message' => "Plugin 'gone' is not installed, so nothing was deleted."],
            $body
        );
    }

    /**
     * A plugin that fatals when WordPress loads it fails its own uninstall, and the API must still be able to remove
     * the plugin that breaks the site: its files go without loading any plugin, and the answer says the uninstall
     * did not run.
     */
    public function test_delete_of_a_plugin_whose_uninstall_fails_deletes_its_files_without_loading_plugins(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 255, 'stdout' => '', 'stderr' => "PHP Fatal error:  Uncaught Error: Call to undefined function broken()\n"],
            ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Plugin 'broken' deactivated.\nSuccess: Deactivated 1 of 1 plugins.\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Deleted 'broken' plugin.\nSuccess: Deleted 1 of 1 plugins.\n", 'stderr' => ''],
        ]);

        $body = $plugins->delete('broken');

        $this->assertSame(
            ['plugin', 'delete', 'broken', '--skip-plugins', '--skip-themes', '--path=/home/alice/example.test/public_html'],
            $calls[3]
        );
        $this->assertSame('broken', $body['plugin']);
        $this->assertSame(
            "Plugin 'broken' was deleted, but its uninstall did not run: PHP Fatal error:  Uncaught Error: Call to undefined function broken()",
            $body['message']
        );
    }

    /**
     * The plugin that breaks the site is still active when its uninstall fails (its deactivation fails with it), and
     * WP-CLI does not delete an active plugin, so it is deactivated without loading any plugin before its files go.
     */
    public function test_delete_of_an_active_plugin_whose_uninstall_fails_deactivates_it_without_loading_plugins_first(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 255, 'stdout' => '', 'stderr' => "PHP Fatal error:  Uncaught Error: Call to undefined function broken()\n"],
            ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Plugin 'broken' deactivated.\nSuccess: Deactivated 1 of 1 plugins.\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Deleted 'broken' plugin.\nSuccess: Deleted 1 of 1 plugins.\n", 'stderr' => ''],
        ]);

        $plugins->delete('broken');

        $this->assertSame(
            ['plugin', 'deactivate', 'broken', '--skip-plugins', '--skip-themes', '--path=/home/alice/example.test/public_html'],
            $calls[2]
        );
        $this->assertSame(['plugin', 'delete'], array_slice($calls[3], 0, 2));
        $this->assertCount(4, $calls);
    }

    public function test_delete_keeps_the_wp_cli_reason_when_the_files_cannot_be_deleted_either(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 1, 'stdout' => "Plugin 'kept' deactivated.\n", 'stderr' => "Error: There has been a critical error on this website.\n"],
            ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => '', 'stderr' => "Warning: Plugin 'kept' isn't active.\n"],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Warning: The 'kept' plugin could not be deleted.\nError: No plugins deleted.\n"],
        ]);

        try {
            $plugins->delete('kept');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(
                "Warning: The 'kept' plugin could not be deleted.\nError: No plugins deleted.",
                $e->getMessage()
            );
            $this->assertSame(422, $e->httpStatus);
        }
    }

    /**
     * A plugin that fatals when WordPress loads it fails `plugin deactivate`, which loads it, and stays active with the
     * site down: it is deactivated again without loading any plugin.
     */
    public function test_deactivate_of_a_plugin_that_breaks_the_site_runs_again_without_loading_plugins(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 255, 'stdout' => '', 'stderr' => "Error: There has been a critical error on this website.\n"],
            ['exit_code' => 0, 'stdout' => "Plugin 'broken' deactivated.\nSuccess: Deactivated 1 of 1 plugins.\n", 'stderr' => ''],
        ]);

        $body = $plugins->deactivate('broken');

        $this->assertSame(
            [
                ['plugin', 'deactivate', 'broken', '--path=/home/alice/example.test/public_html'],
                ['plugin', 'deactivate', 'broken', '--skip-plugins', '--skip-themes', '--path=/home/alice/example.test/public_html'],
            ],
            $calls
        );
        $this->assertSame(
            ['plugin' => 'broken', 'message' => "Plugin 'broken' deactivated.\nSuccess: Deactivated 1 of 1 plugins."],
            $body
        );
    }

    public function test_deactivate_keeps_the_first_wp_cli_reason_when_it_fails_without_loading_plugins_too(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Warning: The 'gone' plugin could not be found.\nError: No plugins deactivated.\n"],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Warning: The 'gone' plugin could not be found.\nError: No plugins deactivated (second run).\n"],
        ]);

        try {
            $plugins->deactivate('gone');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame("Warning: The 'gone' plugin could not be found.\nError: No plugins deactivated.", $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
        $this->assertCount(3, $calls);
        $this->assertSame(['plugin', 'list', '--format=json', '--status=must-use'], array_slice($calls[2], 0, 4));
    }

    /** WP-CLI's `plugin get` and `is-installed` do not see a must-use plugin, so its row from the list is its details. */
    public function test_a_must_use_plugin_the_list_shows_reads_as_installed_with_its_list_row(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: The 'panelalpha-app' plugin could not be found.\n"],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => self::MUST_USE_LIST, 'stderr' => ''],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => self::MUST_USE_LIST, 'stderr' => ''],
        ]);

        $this->assertSame(['name' => 'panelalpha-app', 'status' => 'must-use', 'version' => ''], $plugins->get('panelalpha-app'));
        $this->assertSame(['plugin' => 'panelalpha-app', 'installed' => true], $plugins->installedOrMustUse('panelalpha-app'));
    }

    public function test_the_engines_own_installed_check_still_asks_only_for_a_regular_plugin(): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [
            ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => self::MUST_USE_LIST, 'stderr' => ''],
        ]);

        $this->assertSame(['plugin' => 'panelalpha-app', 'installed' => false], $plugins->isInstalled('panelalpha-app'));
        $this->assertCount(1, $calls);
    }

    /**
     * WP-CLI cannot change a must-use plugin, so a change or delete is refused with 409 rather than "could not be found".
     *
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $failures  what WP-CLI answers before the list
     */
    #[DataProvider('mustUseChanges')]
    public function test_a_change_to_a_must_use_plugin_is_refused_as_must_use(string $change, array $failures, string $what): void
    {
        $calls = [];
        $plugins = $this->pluginsWithRunnerQueue($calls, [...$failures, ['exit_code' => 0, 'stdout' => self::MUST_USE_LIST, 'stderr' => '']]);

        try {
            $plugins->{$change}('panelalpha-app');
            $this->fail('A change to a must-use plugin went ahead.');
        } catch (WordPressException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame(
                "Plugin 'panelalpha-app' is a must-use plugin: WordPress loads it from wp-content/mu-plugins whatever its status, and it cannot be {$what} here.",
                $e->getMessage(),
            );
        }
    }

    /** @return array<string, array{string, list<array{exit_code: int, stdout: string, stderr: string}>, string}> */
    public static function mustUseChanges(): array
    {
        $notFound = ['exit_code' => 1, 'stdout' => '', 'stderr' => "Warning: The 'panelalpha-app' plugin could not be found.\n"];

        return [
            'activate' => ['activate', [$notFound], 'changed'],
            'deactivate' => ['deactivate', [$notFound, $notFound], 'changed'],
            'delete' => ['delete', [$notFound, ['exit_code' => 1, 'stdout' => '', 'stderr' => '']], 'deleted'],
        ];
    }

    public function test_list_passes_fields_and_status(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner($captured);

        $plugins->list('name,status,title', 'active,active-network,inactive');

        $this->assertSame(
            [
                'plugin', 'list', '--format=json', '--fields=name,status,title',
                '--status=active,active-network,inactive', '--path=/home/alice/example.test/public_html',
            ],
            $captured
        );
    }

    public function test_search_passes_fields_and_per_page(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner($captured);

        $plugins->search('seo', 'name,slug,icons', 50);

        $this->assertSame(
            ['plugin', 'search', 'seo', '--format=json', '--fields=name,slug,icons', '--per-page=50', '--path=/home/alice/example.test/public_html'],
            $captured
        );
    }

    public function test_search_queries_wordpress_org_via_wp_cli(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner(
            $captured,
            result: [
                'exit_code' => 0,
                'stdout' => '[{"name":"Contact Form 7","slug":"contact-form-7"}]',
                'stderr' => '',
            ],
        );

        $data = $plugins->search('contact');

        $this->assertSame(
            ['plugin', 'search', 'contact', '--format=json', '--path=/home/alice/example.test/public_html'],
            $captured
        );
        $this->assertSame(
            [['name' => 'Contact Form 7', 'slug' => 'contact-form-7']],
            $data
        );
    }

    public function test_non_zero_exit_throws_with_command_output(): void
    {
        $captured = [];
        $plugins = $this->pluginsWithFakeRunner(
            $captured,
            result: [
                'exit_code' => 1,
                'stdout' => 'Error: Plugin not found.',
                'stderr' => '',
            ],
        );

        try {
            $plugins->activate('missing-plugin');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Plugin not found.', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_run_or_fail_prefers_stderr_then_stdout(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->once()->andReturn([
            'exit_code' => 1,
            'stdout' => 'out-line',
            'stderr' => 'err-line',
        ]);
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        try {
            WpCli::for($user)->runOrFail(['plugin', 'list']);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame("err-line\nout-line", $e->getMessage());
        }
    }

    /**
     * @param  list<list<string>>  $calls
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $results
     */
    private function pluginsWithRunnerQueue(array &$calls, array $results): Plugins
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use (&$calls, &$results): array {
                $calls[] = $args;

                return array_shift($results);
            });
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        return new Plugins(WpCli::for($user));
    }

    /**
     * @param  list<string>  $captured
     * @param  array{exit_code: int, stdout: string, stderr: string}  $result
     */
    private function pluginsWithFakeRunner(
        array &$captured,
        array $result = ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
        ?string $path = null,
        array &$maintenance = [],
        array $maintenanceOn = [],
    ): Plugins {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $runs = 0;
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use (&$captured, &$maintenance, &$runs, &$maintenanceOn, $result): array {
                if (in_array($args[0], ['maintenance-mode', 'eval'], true)) {
                    $maintenance[] = $args;
                    if ($args[1] !== 'is-active') {
                        return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                    }
                    $on = $maintenanceOn === [] ? false : array_shift($maintenanceOn);

                    return ['exit_code' => $on ? 0 : 1, 'stdout' => '', 'stderr' => ''];
                }
                $runs++;
                if ($runs > 1) {
                    throw new \LogicException('WP-CLI ran a second command: '.implode(' ', $args));
                }
                $captured = $args;

                return $result;
            });
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        return new Plugins(WpCli::for($user, $path));
    }

    private function domain(string $documentRoot): Domain
    {
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn($documentRoot);

        return $domain;
    }
}
