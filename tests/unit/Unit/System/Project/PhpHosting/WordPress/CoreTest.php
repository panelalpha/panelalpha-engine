<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Core;
use App\System\Project\PhpHosting\WordPress\DatabaseClientMissing;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Maintenance;
use App\System\Project\PhpHosting\WordPress\WordPressNotFound;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * Contract for named core operations: status body (installed, version and
 * the state WP-CLI's is-installed output names), install/update resource
 * bodies, and the WP-CLI argv the runner received including the resolved
 * --path. Status treats is-installed exit 1 as installed=false, not as a
 * failure; any other non-zero exit is a failure. Download never runs over
 * an existing core and never on a container project, and an update to a
 * release older than the installed one is refused before core update runs.
 */
class CoreTest extends TestCase
{
    private const INSTALL_FIELDS = [
        'url' => 'https://example.test',
        'title' => 'Example Site',
        'admin_user' => 'admin',
        'admin_email' => 'admin@example.com',
        'admin_password' => 'SecurePass123',
    ];

    private const DB_REACHABLE = ['exit_code' => 0, 'stdout' => "1\n1\n", 'stderr' => ''];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_status_returns_installed_and_version_with_default_path(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "6.7.1\n", 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(
            ['core', 'is-installed', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(
            ['core', 'version', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(['installed' => true, 'version' => '6.7.1', 'state' => Core::STATE_INSTALLED], $body);
    }

    public function test_status_with_explicit_path(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '6.6.2', 'stderr' => ''],
            ],
            path: '/home/alice/other.test/public_html',
        );

        $body = $core->status();

        $this->assertSame('--path=/home/alice/other.test/public_html', $sequence[0][2]);
        $this->assertSame('--path=/home/alice/other.test/public_html', $sequence[1][2]);
        $this->assertTrue($body['installed']);
        $this->assertSame('6.6.2', $body['version']);
        $this->assertSame(Core::STATE_INSTALLED, $body['state']);
    }

    public function test_status_not_installed_with_no_output_and_a_reachable_database(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                self::DB_REACHABLE,
                ['exit_code' => 0, 'stdout' => '6.7.1', 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => '6.7.1', 'state' => Core::STATE_NOT_INSTALLED], $body);
        $this->assertSame(
            ['db', 'query', 'SELECT 1', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
    }

    public function test_status_ignores_php_warnings_wordpress_prints_under_cli(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => "Warning: Undefined array key \"HTTP_HOST\" in /home/alice/example.test/public_html/wp-includes/functions.php on line 6473\n",
                ],
                self::DB_REACHABLE,
                ['exit_code' => 0, 'stdout' => "7.1.3\n", 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => '7.1.3', 'state' => Core::STATE_NOT_INSTALLED], $body);
    }

    public function test_status_ignores_php_warnings_written_with_the_error_logs_timestamp(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => "[26-Oct-2026 18:02:15 UTC] PHP Warning:  Undefined array key \"HTTP_HOST\" in /var/www/html/wp-includes/functions.php on line 6567\n"
                        ."Warning: Undefined array key \"HTTP_HOST\" in /var/www/html/wp-includes/functions.php on line 6567\n",
                ],
                self::DB_REACHABLE,
                ['exit_code' => 0, 'stdout' => "7.2\n", 'stderr' => ''],
            ],
        );

        $this->assertSame(Core::STATE_NOT_INSTALLED, $core->status()['state']);
    }

    public function test_status_ignores_php_prefixed_notices_and_deprecations(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => "Deprecated: Creation of dynamic property in /x.php on line 3\n",
                    'stderr' => "PHP Notice:  Undefined index: HTTP_HOST in /x.php on line 9\nPHP Strict Standards:  y in /x.php\n",
                ],
                self::DB_REACHABLE,
                ['exit_code' => 0, 'stdout' => '7.1.3', 'stderr' => ''],
            ],
        );

        $this->assertSame(Core::STATE_NOT_INSTALLED, $core->status()['state']);
    }

    public function test_status_with_a_reachable_database_and_other_output_is_unknown(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => "Warning: Undefined array key \"HTTP_HOST\" in /x.php on line 6473\n"
                        ."Error: It seems, the WordPress core files do not have the proper file permissions.\n",
                ],
                self::DB_REACHABLE,
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: could not read version'],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => null, 'state' => Core::STATE_UNKNOWN], $body);
    }

    public function test_status_without_core_files_is_no_core_with_null_version(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 1,
                'stdout' => '',
                'stderr' => "Error: This does not seem to be a WordPress installation.\n"
                    ."The used path is: /home/alice/example.test/public_html/\n"
                    ."Pass --path=`path/to/wordpress` or run `wp core download`.\n",
            ]],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => null, 'state' => Core::STATE_NO_CORE], $body);
        $this->assertCount(1, $sequence, 'neither the database nor core version is asked without core files');
    }

    public function test_status_without_wp_config_is_no_config_and_keeps_the_version(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => "Error: 'wp-config.php' not found.\nEither create one manually or use `wp config create`.\n",
                ],
                ['exit_code' => 0, 'stdout' => "7.1.3\n", 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => '7.1.3', 'state' => Core::STATE_NO_CONFIG], $body);
        $this->assertSame(['core', 'version'], array_slice($sequence[1], 0, 2), 'the database is not probed without wp-config.php');
    }

    public function test_status_with_a_translated_database_error_is_db_unreachable(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => 'Error: Błąd łączenia się z bazą danych. Oznacza to, że nazwa użytkownika lub hasło '
                        .'w pliku `wp-config.php` nie jest poprawne, albo nie można nawiązać połączenia z serwerem '
                        ."bazy danych `db-does-not-exist.invalid`.\n",
                ],
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => 'Error: Failed to get current SQL modes. Reason: ERROR 2005 (HY000): '
                        ."Unknown server host 'db-does-not-exist.invalid' (-2)\n",
                ],
                ['exit_code' => 0, 'stdout' => "7.1.3\n", 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => '7.1.3', 'state' => Core::STATE_DB_UNREACHABLE], $body);
    }

    public function test_status_reads_a_mysqlcheck_style_client_error_as_db_unreachable(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Error establishing a database connection.\n"],
                [
                    'exit_code' => 2,
                    'stdout' => "mysqlcheck: Got error: 2005: Unknown server host 'db-does-not-exist.invalid' (-2) when trying to connect\n",
                    'stderr' => '',
                ],
                ['exit_code' => 0, 'stdout' => '7.1.3', 'stderr' => ''],
            ],
        );

        $this->assertSame(Core::STATE_DB_UNREACHABLE, $core->status()['state']);
    }

    public function test_status_with_access_denied_is_db_unreachable(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Error establishing a database connection.\n"],
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => 'Error: Failed to get current SQL modes. Reason: ERROR 1045 (28000): '
                        ."Access denied for user 'wp'@'".TestNetwork::container(3)."' (using password: YES)\n",
                ],
                ['exit_code' => 0, 'stdout' => '7.1.3', 'stderr' => ''],
            ],
        );

        $this->assertSame(Core::STATE_DB_UNREACHABLE, $core->status()['state']);
    }

    public function test_status_without_a_mysql_client_says_so_rather_than_db_unreachable(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 127, 'stdout' => '', 'stderr' => "/usr/bin/env: 'mysql': No such file or directory\n"],
                ['exit_code' => 0, 'stdout' => '6.8.3', 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => '6.8.3', 'state' => Core::STATE_NO_DB_CLIENT], $body);
    }

    public function test_status_where_no_container_has_a_mysql_client_says_so(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                new DatabaseClientMissing('WP-CLI\'s database commands need the MySQL client'),
                ['exit_code' => 0, 'stdout' => '6.8.3', 'stderr' => ''],
            ],
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => '6.8.3', 'state' => Core::STATE_NO_DB_CLIENT], $body);
        $this->assertSame(['db', 'query', 'SELECT 1'], array_slice($sequence[1], 0, 3));
    }

    public function test_status_on_a_container_project_with_no_wordpress_is_no_core(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            notFound: 'No WordPress install was found in this project\'s containers.',
        );

        $body = $core->status();

        $this->assertSame(['installed' => false, 'version' => null, 'state' => Core::STATE_NO_CORE], $body);
        $this->assertCount(1, $sequence, 'core version is not asked without core files');
    }

    public function test_status_of_a_site_that_fails_to_load_is_an_error_not_uninstalled(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 255, 'stdout' => '', 'stderr' => 'PHP Fatal error: Uncaught Error in broken-plugin.php']],
        );

        try {
            $core->status();
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('PHP Fatal error: Uncaught Error in broken-plugin.php', $e->getMessage());
            $this->assertCount(1, $sequence, 'core version is not asked');
        }
    }

    public function test_install_can_skip_the_admin_email(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence);

        $core->install([
            'url' => 'https://example.test',
            'title' => 'Example Site',
            'admin_user' => 'admin',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'SecurePass123',
            'skip_email' => true,
        ]);

        $this->assertSame('--skip-email', $sequence[0][7]);
    }

    public function test_status_installed_but_version_fails_throws(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: could not read version'],
            ],
        );

        try {
            $core->status();
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: could not read version', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_install_passes_required_fields_and_default_path(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "Success: WordPress installed successfully.\n", 'stderr' => ''],
            ],
        );

        $body = $core->install([
            'url' => 'https://example.test',
            'title' => 'Example Site',
            'admin_user' => 'admin',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'SecurePass123',
        ]);

        $this->assertSame(
            [
                'core',
                'install',
                '--url=https://example.test',
                '--title=Example Site',
                '--admin_user=admin',
                '--admin_email=admin@example.com',
                '--admin_password=SecurePass123',
                '--path=/home/alice/example.test/public_html',
            ],
            $sequence[0]
        );
        $this->assertSame(['message' => 'Success: WordPress installed successfully.'], $body);
    }

    /** WordPress's own check failed (self-signed name): the install gets the links it gets where it passes. */
    public function test_install_left_with_plain_permalinks_gets_wordpress_own_pretty_structure(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "Success: WordPress installed successfully.\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Success: Rewrite structure set.\nSuccess: Rewrite rules flushed.\n", 'stderr' => ''],
        ]);

        $body = $core->install(self::INSTALL_FIELDS);

        $this->assertSame(['option', 'get', 'permalink_structure', '--path=/home/alice/example.test/public_html'], $sequence[1]);
        $this->assertSame(
            ['rewrite', 'structure', '/%year%/%monthnum%/%day%/%postname%/', '--hard', '--path=/home/alice/example.test/public_html'],
            $sequence[2]
        );
        $this->assertCount(3, $sequence);
        $this->assertSame(['message' => 'Success: WordPress installed successfully.'], $body);
    }

    /** WordPress's check passed and it set a structure itself: left as it is. */
    public function test_install_with_pretty_permalinks_already_is_left_alone(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "Success: WordPress installed successfully.\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "/%year%/%monthnum%/%day%/%postname%/\n", 'stderr' => ''],
        ]);

        $core->install(self::INSTALL_FIELDS);

        $this->assertCount(2, $sequence, 'no rewrite structure');
    }

    /** The install succeeded: a structure that cannot be read or set leaves it as WordPress made it, and still succeeds. */
    public function test_install_succeeds_when_the_permalink_structure_cannot_be_read_or_set(): void
    {
        foreach ([
            [['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: database gone'], 2],
            [['exit_code' => 0, 'stdout' => '', 'stderr' => ''], 3, ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: no']],
        ] as $case) {
            $sequence = [];
            $results = [['exit_code' => 0, 'stdout' => "Success: WordPress installed successfully.\n", 'stderr' => ''], $case[0]];
            if (isset($case[2])) {
                $results[] = $case[2];
            }
            $core = $this->coreWithFakeRunner($sequence, results: $results);

            $this->assertSame(['message' => 'Success: WordPress installed successfully.'], $core->install(self::INSTALL_FIELDS));
            $this->assertCount($case[1], $sequence);
        }
    }

    public function test_install_with_explicit_path(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence, path: '/home/alice/other.test/public_html');

        $core->install([
            'url' => 'https://other.test',
            'title' => 'Other',
            'admin_user' => 'bob',
            'admin_email' => 'bob@example.com',
            'admin_password' => 'AnotherPass1',
        ]);

        $this->assertSame('--path=/home/alice/other.test/public_html', $sequence[0][7]);
    }

    public function test_update_passes_target_version_and_path(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.6.2\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "6.7.1\n", 'stderr' => ''],
            ],
        );

        $body = $core->update('6.7.1');

        $this->assertSame(
            ['core', 'update', '--version=6.7.1', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(
            ['version' => '6.7.1', 'message' => 'Success: WordPress updated successfully.'],
            $body
        );
    }

    /** `core update` replaces the files only; wp-admin shows "Database Update Required" until the database is migrated. */
    public function test_update_migrates_the_database_to_the_new_core(): void
    {
        $sequence = [];
        $databaseUpdates = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.9.12\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "7.2\n", 'stderr' => ''],
            ],
            databaseUpdates: $databaseUpdates,
        );

        $this->assertSame('7.2', $core->update('7.2')['version']);
        $this->assertSame([['core', 'is-installed', '--network'], ['core', 'update-db']], $databaseUpdates);
    }

    public function test_update_of_a_multisite_migrates_every_site(): void
    {
        $sequence = [];
        $databaseUpdates = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.9.12\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "7.2\n", 'stderr' => ''],
            ],
            databaseUpdates: $databaseUpdates,
            multisite: true,
        );

        $core->update('7.2');
        $this->assertSame(['core', 'update-db', '--network'], $databaseUpdates[1]);
    }

    public function test_update_whose_database_migration_fails_says_so(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.9.12\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
            ],
            updateDb: ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Database upgrade failed.'],
        );

        try {
            $core->update('7.2');
            $this->fail('A core update whose database was not migrated answered success.');
        } catch (WordPressException $e) {
            $this->assertStringContainsString('Database upgrade failed', $e->getMessage());
        }
    }

    /** Core_Upgrader deletes .maintenance when it ends; a maintenance mode the customer turned on is put back. */
    public function test_update_puts_back_a_maintenance_mode_the_upgrader_ended(): void
    {
        $sequence = [];
        $maintenance = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.6.2\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "6.7.1\n", 'stderr' => ''],
            ],
            maintenance: $maintenance,
            maintenanceOn: [true, false, true],
        );

        $this->assertSame('6.7.1', $core->update('6.7.1')['version']);

        $this->assertSame(
            [['maintenance-mode', 'is-active'], ['maintenance-mode', 'is-active'], ['maintenance-mode', 'activate'], ['eval', Maintenance::pinCode()], ['maintenance-mode', 'is-active']],
            $maintenance,
        );
    }

    public function test_update_refuses_an_older_version_without_installing_it(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
            ],
        );

        try {
            $core->update('6.9');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('WordPress 7.1.4 is newer than 6.9', $e->getMessage());
            $this->assertStringContainsString('not downgraded', $e->getMessage());
            $this->assertSame(
                [['core', 'version', '--path=/home/alice/example.test/public_html']],
                $sequence,
                'the installed version is read and core update never runs'
            );
        }
    }

    public function test_update_refuses_a_value_wordpress_cannot_publish(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence);

        try {
            $core->update('bogus-9.9.9');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('bogus-9.9.9', $e->getMessage());
            $this->assertStringContainsString('does not publish', $e->getMessage());
            $this->assertSame([], $sequence, 'WP-CLI is never run for a value that is not a release');
        }
    }

    /** wordpress.org publishes betas and release candidates under WordPress's own version format, and WP-CLI installs them. */
    public function test_update_to_a_release_candidate_or_beta_runs_and_reports_it(): void
    {
        foreach (['6.8-RC1', '6.8-beta2', '6.7.2-RC1'] as $version) {
            $sequence = [];
            $core = $this->coreWithFakeRunner(
                $sequence,
                results: [
                    ['exit_code' => 0, 'stdout' => "6.7.1\n", 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => "{$version}\n", 'stderr' => ''],
                ],
            );

            $body = $core->update($version);

            $this->assertSame(
                ['core', 'update', '--version='.$version, '--path=/home/alice/example.test/public_html'],
                $sequence[1]
            );
            $this->assertSame($version, $body['version']);
        }
    }

    public function test_update_refuses_a_release_candidate_older_than_the_installed_release(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.8\n", 'stderr' => ''],
            ],
        );

        try {
            $core->update('6.8-RC1');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertStringContainsString('WordPress 6.8 is newer than 6.8-RC1', $e->getMessage());
            $this->assertSame(1, count($sequence), 'core update never runs');
        }
    }

    public function test_update_refuses_a_pre_release_name_wordpress_does_not_use(): void
    {
        foreach (['6.8-rc1', '6.8-RC', '6.8-gamma1', '6.8-RC1 '] as $version) {
            $sequence = [];
            $core = $this->coreWithFakeRunner($sequence);

            try {
                $core->update($version);
                $this->fail("Expected WordPressException for {$version}");
            } catch (WordPressException $e) {
                $this->assertStringContainsString('does not publish', $e->getMessage());
                $this->assertSame([], $sequence);
            }
        }
    }

    public function test_update_refuses_a_release_wordpress_does_not_publish(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Release not found. Double-check locale or version.\n"],
            ],
        );

        try {
            $core->update('9.9.9');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('9.9.9', $e->getMessage());
            $this->assertSame(
                ['core', 'update', '--version=9.9.9', '--path=/home/alice/example.test/public_html'],
                $sequence[1]
            );
            $this->assertSame(2, count($sequence), 'the version is never read back after a refusal');
        }
    }

    public function test_update_to_latest_runs_without_a_version_and_reports_the_installed_one(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
            ],
        );

        $body = $core->update('latest');

        $this->assertSame(['core', 'update', '--path=/home/alice/example.test/public_html'], $sequence[0]);
        $this->assertSame(['version' => '7.1.4', 'message' => 'Success: WordPress updated successfully.'], $body);
    }

    public function test_update_to_nightly_reports_the_nightly_version_wp_cli_installed(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "7.2-alpha-60000\n", 'stderr' => ''],
            ],
        );

        $body = $core->update('nightly');

        $this->assertSame(
            ['core', 'update', '--version=nightly', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame('7.2-alpha-60000', $body['version']);
    }

    public function test_update_refuses_when_the_install_kept_the_version_it_had(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress is up to date.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
            ],
        );

        try {
            $core->update('8.0.0');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('did not install 8.0.0', $e->getMessage());
            $this->assertStringContainsString('7.1.4', $e->getMessage());
        }
    }

    public function test_update_of_the_installed_version_reports_it_without_reinstalling(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress is up to date.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
            ],
        );

        $body = $core->update('7.1.4');

        $this->assertSame(
            ['core', 'update', '--version=7.1.4', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(['version' => '7.1.4', 'message' => 'Success: WordPress is up to date.'], $body);
    }

    public function test_update_of_a_trailing_zero_release_reports_the_version_wordpress_installs(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "6.6.2\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: WordPress updated successfully.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "6.7\n", 'stderr' => ''],
            ],
        );

        $body = $core->update('6.7.0');

        $this->assertSame(
            ['core', 'update', '--version=6.7.0', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame('6.7', $body['version']);
    }

    public function test_check_update_lists_newer_versions(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 0,
                'stdout' => "Deprecated: Creation of dynamic property in /x.php on line 3\n"
                    .'[{"version":"6.7.1","update_type":"minor","package_url":"https://downloads.wordpress.org/release/wordpress-6.7.1.zip"}]',
                'stderr' => '',
            ]],
        );

        $updates = $core->checkUpdate();

        $this->assertSame(
            ['core', 'check-update', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame([[
            'version' => '6.7.1',
            'update_type' => 'minor',
            'package_url' => 'https://downloads.wordpress.org/release/wordpress-6.7.1.zip',
        ]], $updates);
    }

    public function test_check_update_when_up_to_date_is_an_empty_list(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
        ]);

        $this->assertSame([], $core->checkUpdate());
    }

    public function test_install_non_zero_exit_throws_with_command_output(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => 'Error: WordPress is already installed.',
                    'stderr' => '',
                ],
            ],
        );

        try {
            $core->install([
                'url' => 'https://example.test',
                'title' => 'Example',
                'admin_user' => 'admin',
                'admin_email' => 'admin@example.com',
                'admin_password' => 'SecurePass123',
            ]);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: WordPress is already installed.', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    private const DOWNLOAD_FAILED = [
        'exit_code' => 1,
        'stdout' => "Herunterladen der Aktualisierung von https://de.wordpress.org/wordpress-7.2-de_DE.zip\u{a0}...\n",
        'stderr' => "Error: Der Download ist fehlgeschlagen.\n",
    ];

    public function test_a_release_not_published_in_the_sites_language_is_named(): void
    {
        $sequence = [];

        $this->assertSame(
            "wordpress.org has no https://de.wordpress.org/wordpress-7.2-de_DE.zip (HTTP 404): this version is not published in the site's language, or not yet.",
            $this->addedToAFailedUpdate($sequence, ['exit_code' => 0, 'stdout' => "\nHTTP 404\n", 'stderr' => '']),
        );
        $this->assertSame(['eval', '--skip-plugins', '--skip-themes', '--path=/home/alice/example.test/public_html'], [
            $sequence[2][0], $sequence[2][2], $sequence[2][3], $sequence[2][4],
        ]);
        $this->assertStringContainsString("wp_remote_head('https://de.wordpress.org/wordpress-7.2-de_DE.zip'", $sequence[2][1]);
        $this->assertCount(3, $sequence, 'the version is not read back after a failure');
    }

    public function test_a_download_wordpress_org_refuses_names_its_status(): void
    {
        $sequence = [];

        $this->assertSame(
            'wordpress.org refused https://de.wordpress.org/wordpress-7.2-de_DE.zip with HTTP 503.',
            $this->addedToAFailedUpdate($sequence, ['exit_code' => 0, 'stdout' => "PHP Notice: noise\n\nHTTP 503\n", 'stderr' => '']),
        );
    }

    public function test_a_check_that_finds_nothing_wrong_or_cannot_run_adds_nothing(): void
    {
        foreach ([
            ['exit_code' => 0, 'stdout' => "\nHTTP 200\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\nHTTP 0\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => 'unexpected', 'stderr' => ''],
            ['exit_code' => 255, 'stdout' => "\nHTTP 404\n", 'stderr' => 'Error: eval failed'],
            new \RuntimeException('container gone'),
        ] as $check) {
            $sequence = [];
            $this->assertNull($this->addedToAFailedUpdate($sequence, $check));
        }
    }

    public function test_a_failure_before_the_download_is_not_checked(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence, results: [['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Another update is in progress.\n"]]);

        try {
            $core->update('latest');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Another update is in progress.', $e->getMessage());
        }
        $this->assertCount(1, $sequence);
    }

    /**
     * The line a failed update to 7.2 gains when the check answers $check; null for none.
     *
     * @param  list<list<string>>  $sequence
     * @param  array{exit_code: int, stdout: string, stderr: string}|\Throwable  $check
     */
    private function addedToAFailedUpdate(array &$sequence, array|\Throwable $check): ?string
    {
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "7.1.5\n", 'stderr' => ''], self::DOWNLOAD_FAILED, $check],
        );

        try {
            $core->update('7.2');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $lines = explode("\n", $e->getMessage());
            $this->assertSame('Error: Der Download ist fehlgeschlagen.', $lines[0]);

            return $lines[2] ?? null;
        }
        $this->fail('Expected WordPressException');
    }

    public function test_update_non_zero_exit_throws_with_command_output(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "7.1.4\n", 'stderr' => ''],
                [
                    'exit_code' => 1,
                    'stdout' => "Error: Can't find version 99.0.0",
                    'stderr' => '',
                ],
            ],
        );

        try {
            $core->update('99.0.0');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame("Error: Can't find version 99.0.0", $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_download_without_options_reports_what_wp_cli_downloaded(): void
    {
        $sequence = [];
        $checked = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 0,
                'stdout' => "Downloading WordPress 6.7.1 (en_US)...\nmd5 hash verified: 0123abcd\nSuccess: WordPress downloaded.\n",
                'stderr' => '',
            ]],
            checkedFiles: $checked,
        );

        $body = $core->download();

        $this->assertSame(['core', 'download', '--path=/home/alice/example.test/public_html'], $sequence[0]);
        $this->assertSame(['/home/alice/example.test/public_html/wp-includes/version.php'], $checked);
        $this->assertSame(
            ['version' => '6.7.1', 'locale' => 'en_US', 'path' => '/home/alice/example.test/public_html'],
            $body,
        );
    }

    public function test_download_passes_locale_version_and_explicit_path(): void
    {
        $sequence = [];
        $checked = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 0,
                'stdout' => "Downloading WordPress 6.6.2 (de_DE_formal)...\nSuccess: WordPress downloaded.\n",
                'stderr' => '',
            ]],
            path: '/home/alice/other.test/public_html/blog',
            checkedFiles: $checked,
        );

        $body = $core->download('de_DE_formal', '6.6.2');

        $this->assertSame(
            ['core', 'download', '--locale=de_DE_formal', '--version=6.6.2', '--path=/home/alice/other.test/public_html/blog'],
            $sequence[0],
        );
        $this->assertSame(['/home/alice/other.test/public_html/blog/wp-includes/version.php'], $checked);
        $this->assertSame(
            ['version' => '6.6.2', 'locale' => 'de_DE_formal', 'path' => '/home/alice/other.test/public_html/blog'],
            $body,
        );
    }

    public function test_download_checks_and_fills_the_same_directory_for_a_relative_path(): void
    {
        $sequence = [];
        $checked = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "Success: WordPress downloaded.\n", 'stderr' => '']],
            path: 'other.test/public_html/blog',
            checkedFiles: $checked,
        );

        $body = $core->download();

        $this->assertSame(['/home/alice/other.test/public_html/blog/wp-includes/version.php'], $checked);
        $this->assertSame(['core', 'download', '--path=/home/alice/other.test/public_html/blog'], $sequence[0]);
        $this->assertSame('/home/alice/other.test/public_html/blog', $body['path']);
    }

    public function test_download_into_a_path_outside_the_home_refuses_the_core_already_there(): void
    {
        $sequence = [];
        $checked = [];
        $core = $this->coreWithFakeRunner($sequence, path: '/tmp/wp', coreFilesPresent: true, checkedFiles: $checked);

        try {
            $core->download();
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertStringContainsString('/home/alice/tmp/wp', $e->getMessage());
            $this->assertSame(['/home/alice/tmp/wp/wp-includes/version.php'], $checked);
            $this->assertSame([], $sequence, 'WP-CLI is never run');
        }
    }

    public function test_a_finished_download_announces_the_directory_it_downloaded_into(): void
    {
        $sequence = [];
        $announced = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "Success: WordPress downloaded.\n", 'stderr' => '']],
            installed: function (string $path) use (&$announced): void {
                $announced[] = $path;
            },
        );

        $core->download();

        $this->assertSame(['/home/alice/example.test/public_html'], $announced);
    }

    public function test_a_finished_install_announces_the_directory_it_installed_into(): void
    {
        $sequence = [];
        $announced = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            path: 'other.test/public_html/blog',
            installed: function (string $path) use (&$announced): void {
                $announced[] = $path;
            },
        );

        $core->install([
            'url' => 'https://other.test/blog',
            'title' => 'Blog',
            'admin_user' => 'bob',
            'admin_email' => 'bob@example.com',
            'admin_password' => 'AnotherPass1',
        ]);

        $this->assertSame(['/home/alice/other.test/public_html/blog'], $announced);
    }

    public function test_an_install_into_the_projects_own_containers_announces_nothing(): void
    {
        $captured = [];
        $announced = [];
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'app';
        $user->setDetails(['template' => 'dind']);
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use (&$captured): array {
                $captured[] = $args;

                return ['exit_code' => 0, 'stdout' => $args[0] === 'core' ? "Success: WordPress installed successfully.\n" : "1\n", 'stderr' => ''];
            });
        $user->shouldReceive('project')->andReturn($project);
        $core = new Core(WpCli::for($user), function (string $path) use (&$announced): void {
            $announced[] = $path;
        });

        $core->install([
            'url' => 'https://app.test',
            'title' => 'App',
            'admin_user' => 'admin',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'SecurePass123',
        ]);

        $this->assertSame([], $announced, 'the container runner finds the install itself');
        $this->assertSame('core', $captured[0][0]);
    }

    /** WordPress refused the administrator (a login or e-mail it does not accept) and WP-CLI still said installed. */
    public function test_an_install_that_left_no_administrator_fails(): void
    {
        foreach (["0\n", "NOISE-LINE\n0\n"] as $count) {
            $sequence = [];
            $counts = [];
            $core = $this->coreWithFakeRunner(
                $sequence,
                results: [['exit_code' => 0, 'stdout' => "Success: WordPress installed successfully.\n", 'stderr' => '']],
                administrators: ['exit_code' => 0, 'stdout' => $count, 'stderr' => ''],
                administratorCounts: $counts,
            );

            try {
                $core->install(self::INSTALL_FIELDS);
                $this->fail('An install without an administrator answered success.');
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString('created no administrator', $e->getMessage());
            }
            $this->assertSame([['user', 'list', '--role=administrator', '--format=count']], $counts);
        }
    }

    public function test_an_install_with_its_administrator_or_an_unreadable_count_succeeds(): void
    {
        foreach ([
            ['exit_code' => 0, 'stdout' => "1\n", 'stderr' => ''],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: database gone'],
        ] as $administrators) {
            $sequence = [];
            $core = $this->coreWithFakeRunner(
                $sequence,
                results: [['exit_code' => 0, 'stdout' => "Success: WordPress installed successfully.\n", 'stderr' => '']],
                administrators: $administrators,
            );

            $this->assertSame(['message' => 'Success: WordPress installed successfully.'], $core->install(self::INSTALL_FIELDS));
        }
    }

    /** A site that was there already is left to WP-CLI's own answer. */
    public function test_an_install_over_an_installed_site_counts_nothing(): void
    {
        $sequence = [];
        $counts = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "WordPress is already installed.\n", 'stderr' => '']],
            administrators: ['exit_code' => 0, 'stdout' => "0\n", 'stderr' => ''],
            administratorCounts: $counts,
        );

        $core->install(self::INSTALL_FIELDS);

        $this->assertSame([], $counts);
    }

    public function test_a_refused_or_failed_download_announces_nothing(): void
    {
        $sequence = [];
        $announced = 0;
        $count = function (string $path) use (&$announced): void {
            $announced++;
        };
        $refused = $this->coreWithFakeRunner($sequence, coreFilesPresent: true, installed: $count);
        $failed = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Can't find version 99.0.0"]],
            installed: $count,
        );

        foreach ([$refused, $failed] as $core) {
            try {
                $core->download();
                $this->fail('Expected WordPressException');
            } catch (WordPressException) {
            }
        }

        $this->assertSame(0, $announced);
    }

    public function test_download_falls_back_to_the_request_when_wp_cli_does_not_name_the_version(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "Success: WordPress downloaded.\n", 'stderr' => '']],
        );

        $body = $core->download('pl_PL', 'latest');

        $this->assertSame('latest', $body['version']);
        $this->assertSame('pl_PL', $body['locale']);
    }

    public function test_download_refuses_a_directory_that_already_holds_core(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner($sequence, coreFilesPresent: true);

        try {
            $core->download('pl_PL');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertStringContainsString('/home/alice/example.test/public_html', $e->getMessage());
            $this->assertSame([], $sequence, 'WP-CLI is never run');
        }
    }

    public function test_download_refuses_a_project_running_in_its_own_containers(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setDetails(['template' => 'dind']);
        $user->shouldNotReceive('project');
        $user->shouldNotReceive('getMainDomain');

        try {
            (new Core(WpCli::for($user)))->download();
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('PHP hosting', $e->getMessage());
        }
    }

    public function test_download_non_zero_exit_throws_with_command_output(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Release not found. Double-check locale or version.\n"]],
        );

        try {
            $core->download('xx_XX', '1.0');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Release not found. Double-check locale or version.', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    /** WP-CLI creates a missing directory before it asks wordpress.org for the release. */
    public function test_a_refused_download_removes_the_empty_directory_it_made_and_keeps_one_that_was_there(): void
    {
        $refused = [['exit_code' => 1, 'stdout' => "Creating directory '/home/alice/example.test/third/'.\n", 'stderr' => "Error: Release not found. Double-check locale or version.\n"]];
        $removed = [];
        foreach ([false, true] as $existed) {
            $files = Mockery::mock(FileManager::class);
            $files->shouldReceive('exists')->andReturn($existed);
            $files->shouldReceive('list')->andReturn(['entries' => [], 'path' => '/home/alice/example.test/third', 'truncated' => false, 'total' => 0]);
            $files->shouldReceive('remove')->andReturnUsing(function (string $path, bool $recursive) use (&$removed): void {
                $removed[] = [$path, $recursive];
            });
            $sequence = [];
            $core = $this->coreWithFakeRunner($sequence, results: $refused, path: '/home/alice/example.test/third', files: $files);

            try {
                $core->download(null, '99.0');
                $this->fail('Expected WordPressException');
            } catch (WordPressException $e) {
                $this->assertStringStartsWith('Error: Release not found.', $e->getMessage());
            }
        }

        $this->assertSame([['/home/alice/example.test/third', true]], $removed);
    }

    /** One slow TLS handshake to downloads.wordpress.org lost the whole install. */
    public function test_a_download_that_times_out_is_tried_again(): void
    {
        $sequence = [];
        $pauses = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [
                self::timedOut(),
                ['exit_code' => 0, 'stdout' => "Downloading WordPress 7.2 (en_US)...\nSuccess: WordPress downloaded.\n", 'stderr' => ''],
            ],
            pause: function (int $seconds) use (&$pauses): void {
                $pauses[] = $seconds;
            },
        );

        $body = $core->download();

        $this->assertCount(2, $sequence);
        $this->assertSame($sequence[0], $sequence[1]);
        $this->assertSame([5], $pauses);
        $this->assertSame('7.2', $body['version']);
    }

    public function test_a_download_that_keeps_timing_out_fails_after_a_bounded_number_of_attempts_and_says_why(): void
    {
        $sequence = [];
        $pauses = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: array_fill(0, 5, self::timedOut()),
            pause: function (int $seconds) use (&$pauses): void {
                $pauses[] = $seconds;
            },
        );

        try {
            $core->download();
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertStringContainsString('cURL error 28: SSL connection timeout', $e->getMessage());
            $this->assertStringContainsString('in 3 attempt(s)', $e->getMessage());
        }
        $this->assertCount(Core::DOWNLOAD_ATTEMPTS, $sequence);
        $this->assertSame([5, 15], $pauses);
    }

    public function test_a_download_refused_for_another_reason_is_not_tried_again(): void
    {
        $sequence = [];
        $core = $this->coreWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Release not found. Double-check locale or version.\n"]],
            pause: fn () => $this->fail('no pause expected'),
        );

        try {
            $core->download('xx_XX', '1.0');
            $this->fail('Expected WordPressException');
        } catch (WordPressException) {
        }
        $this->assertCount(1, $sequence);
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private static function timedOut(): array
    {
        return [
            'exit_code' => 1,
            'stdout' => "Downloading WordPress 7.2 (en_US)...\n",
            'stderr' => "Error: Failed to get url 'https://downloads.wordpress.org/release/wordpress-7.2.tar.gz': cURL error 28: SSL connection timeout.\n",
        ];
    }

    /**
     * @param  list<list<string>>  $sequence
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $results
     * @param  list<string>  $checkedFiles
     */
    private function coreWithFakeRunner(
        array &$sequence,
        array $results = [['exit_code' => 0, 'stdout' => '', 'stderr' => '']],
        ?string $path = null,
        bool $coreFilesPresent = false,
        array &$checkedFiles = [],
        ?string $notFound = null,
        ?\Closure $installed = null,
        ?\Closure $pause = null,
        array &$maintenance = [],
        array $maintenanceOn = [],
        array &$databaseUpdates = [],
        bool $multisite = false,
        array $updateDb = ['exit_code' => 0, 'stdout' => 'Success: WordPress database upgraded successfully from db version 60717 to 64486.', 'stderr' => ''],
        ?FileManager $files = null,
        array $administrators = ['exit_code' => 0, 'stdout' => "1\n", 'stderr' => ''],
        array &$administratorCounts = [],
    ): Core {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $files ??= Mockery::mock(FileManager::class);
        $files->shouldReceive('isFile')->andReturnUsing(function (string $file) use (&$checkedFiles, $coreFilesPresent): bool {
            $checkedFiles[] = $file;

            return $coreFilesPresent;
        });
        $project->shouldReceive('fileManager')->andReturn($files);
        $call = 0;
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use (&$sequence, &$call, &$maintenance, &$maintenanceOn, &$databaseUpdates, $results, $notFound, $multisite, $updateDb, $administrators, &$administratorCounts): array {
                if ($notFound === null && array_slice($args, 0, 3) === ['user', 'list', '--role=administrator']) {
                    $administratorCounts[] = array_slice($args, 0, -1);

                    return $administrators;
                }
                if ($notFound === null && ($args[1] ?? '') === 'update-db') {
                    $databaseUpdates[] = array_slice($args, 0, -1);

                    return $updateDb;
                }
                if ($notFound === null && array_slice($args, 0, 3) === ['core', 'is-installed', '--network']) {
                    $databaseUpdates[] = array_slice($args, 0, -1);

                    return ['exit_code' => $multisite ? 0 : 1, 'stdout' => '', 'stderr' => ''];
                }
                $maintenanceCall = $args[0] === 'maintenance-mode' || ($args[0] === 'eval' && $args[1] === Maintenance::pinCode());
                if ($maintenanceCall && $notFound === null) {
                    $maintenance[] = array_slice($args, 0, -1);
                    if ($args[1] !== 'is-active') {
                        return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                    }
                    $on = $maintenanceOn === [] ? false : array_shift($maintenanceOn);

                    return ['exit_code' => $on ? 0 : 1, 'stdout' => '', 'stderr' => ''];
                }
                $sequence[] = $args;
                if ($notFound !== null) {
                    throw new WordPressNotFound($notFound);
                }
                $result = $results[$call] ?? ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                $call++;
                if ($result instanceof \Throwable) {
                    throw $result;
                }

                return $result;
            });
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        return new Core(WpCli::for($user, $path), $installed, $pause);
    }

    private function domain(string $documentRoot): Domain
    {
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn($documentRoot);

        return $domain;
    }
}
