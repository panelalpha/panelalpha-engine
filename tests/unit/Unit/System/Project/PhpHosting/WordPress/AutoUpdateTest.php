<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\AutoUpdate;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Contract for the auto-update resource: one read and one write with core,
 * plugins, and themes fields, and the WP-CLI argv including resolved --path.
 */
class AutoUpdateTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_maps_core_plugins_and_themes(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "\"minor\"\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"enabled"},{"name":"hello","status":"enabled"}]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[{"name":"twentytwentyfour","status":"disabled"}]', 'stderr' => ''],
            ],
        );

        $body = $auto->get();

        $this->assertSame(
            ['config', 'get', 'WP_AUTO_UPDATE_CORE', '--type=constant', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(
            ['plugin', 'auto-updates', 'status', '--all', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(
            ['theme', 'auto-updates', 'status', '--all', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[2]
        );
        $this->assertSame(
            ['config', 'get', 'DISALLOW_FILE_MODS', '--type=constant', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[3]
        );
        $this->assertSame(
            ['config', 'get', 'AUTOMATIC_UPDATER_DISABLED', '--type=constant', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[4]
        );
        $this->assertSame(
            [
                'core' => 'minor',
                'plugins' => 'on',
                'themes' => 'off',
                'plugin_items' => ['akismet' => 'enabled', 'hello' => 'enabled'],
                'theme_items' => ['twentytwentyfour' => 'disabled'],
                'blocked_by' => [],
            ],
            $body
        );
    }

    /** WP-CLI prints only an empty line for `auto-updates status --all --format=json` when nothing is installed. */
    public function test_get_of_a_site_without_plugins_lists_none(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "\"minor\"\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[{"name":"twentytwentyfour","status":"disabled"}]', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $body = $auto->get();

        $this->assertSame([], $body['plugin_items']);
        $this->assertSame('on', $body['plugins']);
        $this->assertSame('off', $body['themes']);
    }

    /** WP-CLI 2.8 prints `Success: No plugins installed.` (exit 0) instead of JSON when nothing is installed. */
    public function test_get_of_a_site_whose_wp_cli_says_no_plugins_installed_lists_none(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "\"minor\"\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "Success: No plugins installed.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "Success: No themes installed.\n", 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $body = $auto->get();

        $this->assertSame([], $body['plugin_items']);
        $this->assertSame('on', $body['plugins']);
        $this->assertSame([], $body['theme_items']);
    }

    public function test_set_on_a_site_without_plugins_succeeds(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: No plugins provided to enable auto-updates for.'],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $this->assertSame(['plugins' => 'on'], $auto->set(['plugins' => 'on']));
    }

    /**
     * WordPress compares WP_AUTO_UPDATE_CORE strictly, so any value but false, true, a development channel and 'minor'
     * leaves its default: minor updates on. The string 'false' is what the config route writes without raw.
     */
    public function test_get_reads_a_core_value_wordpress_does_not_compare_equal_as_minor(): void
    {
        foreach (['"false"', '"true"', '"off"', '"on"', '1', '0', '"bogus"', 'null'] as $raw) {
            $sequence = [];
            $auto = $this->autoUpdateWithFakeRunner(
                $sequence,
                results: [
                    ['exit_code' => 0, 'stdout' => $raw."\n", 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"enabled"}]', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[{"name":"twentytwentyfour","status":"disabled"}]', 'stderr' => ''],
                ],
            );

            $body = $auto->get();

            $this->assertSame('minor', $body['core'], $raw);
            $this->assertSame([], $body['blocked_by'], $raw);
            $this->assertSame(['akismet' => 'enabled'], $body['plugin_items'], $raw);
        }
    }

    public function test_get_reads_a_development_channel_as_every_update(): void
    {
        foreach (['"beta"', '"rc"', '"development"', '"branch-development"'] as $raw) {
            $sequence = [];
            $auto = $this->autoUpdateWithFakeRunner($sequence, results: [
                ['exit_code' => 0, 'stdout' => $raw."\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
            ]);

            $this->assertSame('on', $auto->get()['core'], $raw);
        }
    }

    public function test_get_reports_disallow_file_mods_and_automatic_updater_disabled(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'minor', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'true', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '1', 'stderr' => ''],
            ],
        );

        $this->assertSame(['DISALLOW_FILE_MODS', 'AUTOMATIC_UPDATER_DISABLED'], $auto->get()['blocked_by']);
    }

    public function test_get_blocked_by_keeps_a_fixed_order(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '"bogus"', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'true', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'true', 'stderr' => ''],
            ],
        );

        $this->assertSame(
            ['DISALLOW_FILE_MODS', 'AUTOMATIC_UPDATER_DISABLED'],
            $auto->get()['blocked_by'],
        );
    }

    /**
     * WordPress tests DISALLOW_FILE_MODS and AUTOMATIC_UPDATER_DISABLED as PHP does: any non-empty string but '0'
     * blocks updates, the string 'false' too.
     */
    public function test_get_blocking_constant_counts_what_php_reads_as_true(): void
    {
        $blocked = ['true', '1', '"1"', '"true"', '"on"', '"false"', '"off"', '"no"', '2', '0.5', '["x"]'];
        $notBlocked = [
            ['exit_code' => 0, 'stdout' => 'false'],
            ['exit_code' => 0, 'stdout' => '0'],
            ['exit_code' => 0, 'stdout' => '"0"'],
            ['exit_code' => 0, 'stdout' => '""'],
            ['exit_code' => 0, 'stdout' => 'null'],
            ['exit_code' => 0, 'stdout' => '0.0'],
            ['exit_code' => 0, 'stdout' => '[]'],
            ['exit_code' => 0, 'stdout' => ''],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Constant DISALLOW_FILE_MODS not defined.'],
            ['stdout' => 'true'],  // no exit_code: treated as a failure
        ];

        foreach ($blocked as $raw) {
            $sequence = [];
            $auto = $this->autoUpdateWithFakeRunner(
                $sequence,
                results: [
                    ['exit_code' => 0, 'stdout' => 'minor', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => $raw, 'stderr' => ''],
                ],
            );
            $this->assertSame(['DISALLOW_FILE_MODS'], $auto->get()['blocked_by'], $raw);
        }

        foreach ($notBlocked as $result) {
            $sequence = [];
            $auto = $this->autoUpdateWithFakeRunner(
                $sequence,
                results: [
                    ['exit_code' => 0, 'stdout' => 'minor', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                    ['stderr' => '', ...$result],
                ],
            );
            $this->assertSame([], $auto->get()['blocked_by'], $result['stdout']);
        }
    }

    public function test_get_valid_core_false_is_not_blocked(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'false', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
            ],
        );

        $body = $auto->get();

        $this->assertSame('off', $body['core']);
        $this->assertSame([], $body['blocked_by']);
    }

    public function test_get_reports_a_partly_enabled_type_item_by_item(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'true', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"enabled"},{"name":"hello","status":"disabled"}]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
            ],
        );

        $body = $auto->get();

        $this->assertSame('off', $body['plugins']);
        $this->assertSame(['akismet' => 'enabled', 'hello' => 'disabled'], $body['plugin_items']);
    }

    public function test_get_missing_core_constant_defaults_to_minor(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: not defined'],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
            ],
        );

        $body = $auto->get();

        $this->assertSame('minor', $body['core']);
        $this->assertSame('on', $body['plugins']);
        $this->assertSame('on', $body['themes']);
    }

    public function test_get_maps_core_true_false(): void
    {
        foreach ([['true', 'on'], ['false', 'off'], ['"minor"', 'minor']] as [$raw, $expected]) {
            $sequence = [];
            $auto = $this->autoUpdateWithFakeRunner(
                $sequence,
                results: [
                    ['exit_code' => 0, 'stdout' => $raw, 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                    ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                ],
            );
            $this->assertSame($expected, $auto->get()['core'], $raw);
        }
    }

    public function test_set_writes_core_plugins_and_themes(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'Success: Updated the constant.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: Enabled plugin auto-updates.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: Disabled theme auto-updates.', 'stderr' => ''],
            ],
        );

        $body = $auto->set(['core' => 'on', 'plugins' => 'on', 'themes' => 'off']);

        $this->assertSame(
            ['config', 'set', 'WP_AUTO_UPDATE_CORE', 'true', '--type=constant', '--raw', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(
            ['plugin', 'auto-updates', 'enable', '--all', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(
            ['theme', 'auto-updates', 'disable', '--all', '--path=/home/alice/example.test/public_html'],
            $sequence[2]
        );
        $this->assertSame(['core' => 'on', 'plugins' => 'on', 'themes' => 'off'], $body);
    }

    public function test_set_core_off_and_minor(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner($sequence, path: '/home/alice/other.test/public_html');

        $auto->set(['core' => 'off', 'plugins' => 'off', 'themes' => 'on']);

        $this->assertSame('false', $sequence[0][3]);
        $this->assertSame('--path=/home/alice/other.test/public_html', $sequence[0][6]);
        $this->assertSame(
            ['plugin', 'auto-updates', 'disable', '--all', '--path=/home/alice/other.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(
            ['theme', 'auto-updates', 'enable', '--all', '--path=/home/alice/other.test/public_html'],
            $sequence[2]
        );

        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner($sequence);
        $auto->set(['core' => 'minor', 'plugins' => 'off', 'themes' => 'off']);
        // A string, not --raw: raw `minor` is an undefined constant that breaks the site.
        $this->assertSame(
            ['config', 'set', 'WP_AUTO_UPDATE_CORE', 'minor', '--type=constant', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
    }

    public function test_set_writes_only_the_fields_given(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner($sequence);

        $body = $auto->set(['plugins' => 'on']);

        $this->assertSame(
            [['plugin', 'auto-updates', 'enable', '--all', '--path=/home/alice/example.test/public_html']],
            $sequence
        );
        $this->assertSame(['plugins' => 'on'], $body);
    }

    public function test_set_succeeds_when_some_items_already_had_the_state(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => '',
                    'stderr' => "Warning: Auto-updates already enabled for plugin hello-dolly.\nError: Only enabled 3 of 4 plugin auto-updates.",
                ],
                ['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"enabled"},{"name":"hello-dolly","status":"enabled"}]', 'stderr' => ''],
            ],
        );

        $this->assertSame(['plugins' => 'on'], $auto->set(['plugins' => 'on']));
        $this->assertSame(['plugin', 'auto-updates', 'status', '--all', '--format=json', '--path=/home/alice/example.test/public_html'], $sequence[1]);
    }

    public function test_set_fails_when_an_item_did_not_get_the_state(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Only disabled 1 of 2 theme auto-updates.'],
                ['exit_code' => 0, 'stdout' => '[{"name":"a","status":"disabled"},{"name":"b","status":"enabled"}]', 'stderr' => ''],
            ],
        );

        try {
            $auto->set(['themes' => 'off']);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Only disabled 1 of 2 theme auto-updates.', $e->getMessage());
        }
    }

    public function test_set_nonzero_exit_throws(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => 'Error: could not set constant', 'stderr' => '']],
        );

        try {
            $auto->set(['core' => 'on', 'plugins' => 'on', 'themes' => 'on']);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: could not set constant', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_set_items_runs_one_call_per_state_with_only_the_slugs_named(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"disabled"},{"name":"hello","status":"disabled"},{"name":"jetpack","status":"enabled"}]', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '[{"name":"astra","status":"enabled"}]', 'stderr' => ''],
            ],
        );

        $body = $auto->set(['plugin_items' => ['akismet' => 'on', 'jetpack' => 'off', 'hello' => 'on'], 'theme_items' => ['astra' => 'off']]);

        $root = '--path=/home/alice/example.test/public_html';
        $this->assertSame([
            ['plugin', 'auto-updates', 'status', '--all', '--format=json', $root],
            ['theme', 'auto-updates', 'status', '--all', '--format=json', $root],
            ['plugin', 'auto-updates', 'enable', 'akismet', 'hello', $root],
            ['plugin', 'auto-updates', 'disable', 'jetpack', $root],
            ['theme', 'auto-updates', 'disable', 'astra', $root],
        ], $sequence);
        $this->assertSame(['plugin_items' => ['akismet' => 'on', 'jetpack' => 'off', 'hello' => 'on'], 'theme_items' => ['astra' => 'off']], $body);
    }

    public function test_set_items_succeeds_when_an_item_already_had_the_state(): void
    {
        $statuses = ['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"enabled"},{"name":"hello","status":"disabled"}]', 'stderr' => ''];
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                $statuses,
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Warning: Auto-updates already enabled for plugin akismet.\nError: No plugins auto-updates enabled."],
                $statuses,
            ],
        );

        $this->assertSame(['plugin_items' => ['akismet' => 'on']], $auto->set(['plugin_items' => ['akismet' => 'on']]));
        $this->assertCount(3, $sequence);
        $this->assertSame(['plugin', 'auto-updates', 'status', '--all', '--format=json', '--path=/home/alice/example.test/public_html'], $sequence[2]);
    }

    public function test_set_items_fails_with_the_call_of_the_item_that_did_not_get_its_state(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '[{"name":"a","status":"disabled"},{"name":"b","status":"enabled"}]', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Warning: Auto-updates already enabled for theme a.'],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Could not disable b.'],
                ['exit_code' => 0, 'stdout' => '[{"name":"a","status":"enabled"},{"name":"b","status":"enabled"}]', 'stderr' => ''],
            ],
        );

        try {
            $auto->set(['theme_items' => ['a' => 'on', 'b' => 'off']]);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Could not disable b.', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_set_items_refuses_a_state_other_than_on_or_off_before_any_write(): void
    {
        $sequence = [];
        $auto = $this->autoUpdateWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => '[{"name":"akismet","status":"disabled"}]', 'stderr' => '']],
        );

        try {
            $auto->set(['plugin_items' => ['akismet' => 'enabled']]);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Invalid plugin auto-update mode for akismet: enabled.', $e->getMessage());
        }
        $this->assertCount(1, $sequence, 'only the read ran');
    }

    /**
     * Each mode reads back as written: WP-CLI echoes a false constant as an empty line, so the read asks for JSON.
     */
    public function test_each_core_mode_written_reads_back_as_itself(): void
    {
        foreach (['off', 'on', 'minor'] as $mode) {
            $auto = $this->autoUpdateOn($this->wordPressConfig());

            $auto->set(['core' => $mode]);

            $this->assertSame($mode, $auto->get()['core'], $mode);
        }
    }

    /**
     * `wp config set` and `wp config get` on one constant, printed the way WP_CLI::print_value() prints a scalar.
     *
     * @return \Closure(list<string>): array{exit_code: int, stdout: string, stderr: string}
     */
    private function wordPressConfig(): \Closure
    {
        $constant = null;

        return function (array $args) use (&$constant): array {
            if (array_slice($args, 0, 2) === ['config', 'set']) {
                $constant = in_array('--raw', $args, true) ? $args[3] === 'true' : $args[3];
            }
            $printed = in_array('--format=json', $args, true) ? json_encode($constant) : (string) $constant;
            $stdout = array_slice($args, 0, 2) === ['config', 'get'] ? $printed."\n" : '[]';

            return ['exit_code' => 0, 'stdout' => $stdout, 'stderr' => ''];
        };
    }

    /**
     * @param  list<list<string>>  $sequence
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $results
     */
    private function autoUpdateWithFakeRunner(
        array &$sequence,
        array $results = [['exit_code' => 0, 'stdout' => '', 'stderr' => '']],
        ?string $path = null,
    ): AutoUpdate {
        $call = 0;

        return $this->autoUpdateOn(function (array $args) use (&$sequence, &$call, $results): array {
            $sequence[] = $args;
            $result = $results[$call] ?? ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
            $call++;

            return $result;
        }, $path);
    }

    /**
     * @param  \Closure(list<string>): array{exit_code: int, stdout: string, stderr: string}  $wpCli
     */
    private function autoUpdateOn(\Closure $wpCli, ?string $path = null): AutoUpdate
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing($wpCli);
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        return new AutoUpdate(WpCli::for($user, $path));
    }

    private function domain(string $documentRoot): Domain
    {
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn($documentRoot);

        return $domain;
    }
}
