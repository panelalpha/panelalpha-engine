<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Config;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Illuminate\Database\Eloquent\Collection;
use Mockery;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * Contract for named wp-config constant operations: list/get/set/delete
 * resource bodies, failure as Exception, and WP-CLI argv including --path.
 */
class ConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_list_returns_constants_only_with_default_path(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 0,
                'stdout' => json_encode([
                    ['key' => 'DB_NAME', 'value' => 'wp', 'type' => 'constant'],
                    ['key' => 'table_prefix', 'value' => 'wp_', 'type' => 'variable'],
                    ['key' => 'WP_DEBUG', 'value' => '1', 'type' => 'constant'],
                ]),
                'stderr' => '',
            ]],
        );

        $body = $config->list();

        $this->assertSame(
            ['config', 'list', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(
            [
                ['key' => 'DB_NAME', 'value' => 'wp', 'type' => 'constant'],
                ['key' => 'WP_DEBUG', 'value' => '1', 'type' => 'constant'],
            ],
            $body
        );
    }

    public function test_list_masked_leaves_out_the_database_password_and_the_keys_and_salts(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [[
            'exit_code' => 0,
            'stdout' => json_encode([
                ['name' => 'DB_NAME', 'value' => 'alice_wp', 'type' => 'constant'],
                ['name' => 'DB_PASSWORD', 'value' => 'hunter2-secret', 'type' => 'constant'],
                ['name' => 'AUTH_KEY', 'value' => 'k1', 'type' => 'constant'],
                ['name' => 'NONCE_SALT', 'value' => 's1', 'type' => 'constant'],
                ['name' => 'WP_DEBUG', 'value' => false, 'type' => 'constant'],
            ]),
            'stderr' => '',
        ]]);

        $this->assertSame([
            ['name' => 'DB_NAME', 'value' => 'alice_wp', 'type' => 'constant'],
            ['name' => 'DB_PASSWORD', 'value' => null, 'type' => 'constant', 'masked' => true],
            ['name' => 'AUTH_KEY', 'value' => null, 'type' => 'constant', 'masked' => true],
            ['name' => 'NONCE_SALT', 'value' => null, 'type' => 'constant', 'masked' => true],
            ['name' => 'WP_DEBUG', 'value' => false, 'type' => 'constant'],
        ], $config->listMasked());
    }

    public function test_get_masked_reads_a_secret_as_no_value_and_any_other_entry_as_it_is(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "\"hunter2-secret\"\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\"alice_wp\"\n", 'stderr' => ''],
        ]);

        $this->assertSame(['constant' => 'DB_PASSWORD', 'value' => null, 'masked' => true], $config->getMasked('DB_PASSWORD'));
        $this->assertSame(['constant' => 'DB_NAME', 'value' => 'alice_wp'], $config->getMasked('DB_NAME'));
    }

    public function test_get_masked_of_an_undefined_secret_fails_as_get_does(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: The constant 'LOGGED_IN_KEY' is not defined in the 'wp-config.php' file.\n"],
        ]);

        $this->expectException(WordPressException::class);
        $config->getMasked('LOGGED_IN_KEY');
    }

    public function test_list_all_keeps_variables(): void
    {
        $rows = [
            ['key' => 'DB_NAME', 'value' => 'wp', 'type' => 'constant'],
            ['key' => 'table_prefix', 'value' => 'wp_', 'type' => 'variable'],
        ];
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [['exit_code' => 0, 'stdout' => json_encode($rows), 'stderr' => '']]);

        $this->assertSame($rows, $config->list('all'));
    }

    public function test_get_a_variable(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [['exit_code' => 0, 'stdout' => "\"wp_\"\n", 'stderr' => '']]);

        $body = $config->get('table_prefix', 'variable');

        $this->assertSame(
            ['config', 'get', 'table_prefix', '--type=variable', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(['constant' => 'table_prefix', 'value' => 'wp_'], $body);
    }

    public function test_get_keeps_the_type_wp_config_defines(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "false\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\"\"\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "true\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "-1\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "0\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\"256M\"\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "null\n", 'stderr' => ''],
        ]);

        $values = [];
        foreach (['WP_DEBUG', 'EMPTY_CONST', 'WP_DEBUG_DISPLAY', 'WP_POST_REVISIONS', 'ZERO', 'WP_MEMORY_LIMIT', 'A_NULL'] as $name) {
            $values[$name] = $config->get($name)['value'];
        }

        $this->assertSame([
            'WP_DEBUG' => false,
            'EMPTY_CONST' => '',
            'WP_DEBUG_DISPLAY' => true,
            'WP_POST_REVISIONS' => -1,
            'ZERO' => 0,
            'WP_MEMORY_LIMIT' => '256M',
            'A_NULL' => null,
        ], $values);
        $this->assertNotSame($values['WP_DEBUG'], $values['EMPTY_CONST']);
    }

    public function test_get_decodes_an_array_value(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => '{"host":"'.TestNetwork::LOOPBACK.'","port":6379}', 'stderr' => '']],
        );

        $body = $config->get('WP_REDIS_CONFIG', 'all');

        $this->assertSame(
            ['config', 'get', 'WP_REDIS_CONFIG', '--type=all', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(['host' => TestNetwork::LOOPBACK, 'port' => 6379], $body['value']);
    }

    /** Each byte of it that is not UTF-8 reads as U+FFFD, so a JSON answer can carry it. */
    public function test_get_reads_a_value_json_cannot_carry_as_plain_output(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\xc3\x28\n", 'stderr' => ''],
        ]);

        $body = $config->get('SALT');

        $this->assertSame(
            ['config', 'get', 'SALT', '--type=constant', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame("\u{FFFD}(", $body['value']);
    }

    public function test_set_an_empty_variable(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        $config->set('custom_var', '', type: 'variable');

        $this->assertSame(
            ['config', 'set', 'custom_var', '', '--type=variable', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
    }

    public function test_create_names_the_projects_database_and_user_as_the_mysql_routes_stored_them(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            databases: [new MysqlDatabase(['database' => 'alice_blog'])],
            mysqlUsers: [new MysqlUser(['user' => 'alice_blogu'])],
        );

        $config->create(['dbname' => 'blog', 'dbuser' => 'blogu', 'dbhost' => 'db.test']);
        $config->create(['dbname' => 'alice_blog', 'dbuser' => 'alice_blogu', 'dbhost' => 'db.test']);
        $config->create(['dbname' => 'shop', 'dbuser' => 'shopu', 'dbhost' => 'db.test']);

        $this->assertSame(['--dbname=alice_blog', '--dbuser=alice_blogu'], array_slice($sequence[0], 2, 2));
        $this->assertSame(['--dbname=alice_blog', '--dbuser=alice_blogu'], array_slice($sequence[1], 2, 2));
        $this->assertSame(['--dbname=shop', '--dbuser=shopu'], array_slice($sequence[2], 2, 2));
    }

    public function test_create_passes_the_given_credentials_and_flags(): void
    {
        $sequence = [];
        $modes = [];
        $config = $this->configWithFakeRunner($sequence, modes: $modes, results: [
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: 'wp-config.php' not found.\n"],
            ['exit_code' => 0, 'stdout' => "Success: Generated 'wp-config.php' file.\n", 'stderr' => ''],
        ]);

        $body = $config->create([
            'dbname' => 'alice_wp',
            'dbuser' => 'alice_u',
            'dbpass' => ' p@ss ',
            'dbhost' => 'localhost:3306',
            'dbprefix' => 'wp_',
            'dbcharset' => 'utf8mb4',
            'locale' => 'pl_PL',
            'force' => true,
            'skip_check' => false,
        ]);

        $this->assertSame([
            'config', 'create',
            '--dbname=alice_wp', '--dbuser=alice_u', '--dbpass= p@ss ', '--dbhost=localhost:3306',
            '--dbprefix=wp_', '--dbcharset=utf8mb4', '--locale=pl_PL', '--force', '--exec=umask(0077);',
            '--path=/home/alice/example.test/public_html',
        ], $sequence[1]);
        $this->assertSame(['message' => "Success: Generated 'wp-config.php' file."], $body);
        $this->assertSame(['/home/alice/example.test/public_html/wp-config.php' => '600'], $modes);
    }

    public function test_create_omits_what_is_not_given(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        $config->create(['dbname' => 'db', 'dbuser' => 'u', 'dbpass' => '', 'dbhost' => 'db.test', 'skip_check' => true]);

        $this->assertSame([
            'config', 'create', '--dbname=db', '--dbuser=u', '--dbpass=', '--dbhost=db.test', '--skip-check',
            '--exec=umask(0077);', '--path=/home/alice/example.test/public_html',
        ], $sequence[0]);
    }

    public function test_delete_with_type_all(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        $config->delete('DISABLE_WP_CRON', 'all');

        $this->assertSame(
            ['config', 'delete', 'DISABLE_WP_CRON', '--type=all', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
    }

    public function test_an_unknown_type_is_refused_before_running_wp_cli(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        try {
            $config->get('X', 'everything');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Invalid wp-config type: everything.', $e->getMessage());
            $this->assertSame([], $sequence);
        }
    }

    public function test_get_returns_constant_value_with_explicit_path(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "\"https://other.test\"\n", 'stderr' => '']],
            path: '/home/alice/other.test/public_html',
        );

        $body = $config->get('WP_HOME');

        $this->assertSame(
            ['config', 'get', 'WP_HOME', '--type=constant', '--format=json', '--path=/home/alice/other.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(['constant' => 'WP_HOME', 'value' => 'https://other.test'], $body);
    }

    public function test_set_passes_raw_flag_and_returns_body(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "Success: Updated the constant 'WP_DEBUG' in the 'wp-config.php' file with the raw value 'true'.\n", 'stderr' => '']],
        );

        $body = $config->set('WP_DEBUG', 'true', raw: true);

        $this->assertSame(
            ['config', 'set', 'WP_DEBUG', 'true', '--type=constant', '--raw', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame('WP_DEBUG', $body['constant']);
        $this->assertSame('true', $body['value']);
        $this->assertStringContainsString('Success:', $body['message']);
    }

    public function test_set_without_raw_omits_raw_flag(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        $config->set('CUSTOM_KEY', 'hello');

        $this->assertSame(
            ['config', 'set', 'CUSTOM_KEY', 'hello', '--type=constant', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
    }

    public function test_set_writes_a_value_of_the_longest_length(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);
        $value = str_repeat('a', Config::MAX_VALUE_LENGTH);

        $body = $config->set('BIG', $value);

        $this->assertSame($value, $sequence[0][3]);
        $this->assertSame($value, $body['value']);
    }

    public function test_a_longer_value_is_refused_before_wp_cli_runs(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        try {
            $config->set('BIG', str_repeat('a', Config::MAX_VALUE_LENGTH + 1));
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('at most 16384 bytes', $e->getMessage());
            $this->assertStringContainsString('this one is 16385', $e->getMessage());
            $this->assertSame([], $sequence);
        }
    }

    /** The name is written into wp-config.php as PHP, so one that is no PHP identifier (e.g. 5 000 characters) is refused. */
    public function test_a_name_that_is_no_php_identifier_is_refused_before_wp_cli_runs(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        foreach ([str_repeat('H', Config::MAX_NAME_LENGTH + 1), 'A B', "X', 1); echo('", '1ST', '', 'MY-CONST', '$'] as $name) {
            try {
                $config->set($name, 'v');
                $this->fail("'{$name}' was written");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString('cannot be a wp-config.php name', $e->getMessage());
            }
        }
        $this->assertSame([], $sequence);

        $config->set(str_repeat('H', Config::MAX_NAME_LENGTH), 'v');
        $config->set('$custom_var', 'v', type: 'variable');
        $this->assertCount(2, $sequence);
    }

    public function test_a_longer_credential_is_refused_before_wp_cli_runs(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        try {
            $config->create(['dbname' => 'db', 'dbuser' => 'u', 'dbhost' => 'db.test', 'dbpass' => str_repeat('p', Config::MAX_VALUE_LENGTH + 1)]);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('at most 16384 bytes', $e->getMessage());
            $this->assertSame([], $sequence);
        }
    }

    public function test_a_value_starting_with_a_dash_goes_as_the_raw_php_that_writes_the_same_line(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        $quoted = $config->set('WP_MEMORY_LIMIT', '--exec=x');
        $raw = $config->set('WP_POST_REVISIONS', '-1', raw: true);

        $this->assertSame(
            ['config', 'set', 'WP_MEMORY_LIMIT', "'--exec=x'", '--type=constant', '--raw', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(
            ['config', 'set', 'WP_POST_REVISIONS', '(-1)', '--type=constant', '--raw', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame('--exec=x', $quoted['value']);
        $this->assertSame('-1', $raw['value']);
    }

    /**
     * WP-CLI writes the line through preg_replace(), which reads `\\` in the quoted value it writes as
     * one backslash. A DB_PASSWORD ending in a backslash became `'…\'`, a wp-config.php PHP cannot parse. This writes
     * each value the way WP-CLI 2.8.1's config transformer does and reads the result back as PHP would.
     */
    public function test_a_value_with_a_backslash_is_written_back_as_it_was_given(): void
    {
        foreach (['pa55w0rd\\', 'a\\b', "it's \\\\ \"quoted\" \$HOME {\$x}\\", '-dash\\', "tab\there\\"] as $value) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence);

            $body = $config->set('DB_PASSWORD', $value);

            $args = $sequence[0];
            $raw = in_array('--raw', $args, true);
            $this->assertSame(['config', 'set', 'DB_PASSWORD'], array_slice($args, 0, 3), $value);
            $written = self::writtenByWpCli($args[3], $raw);
            $this->assertSame($value, self::phpStringLiteral($written), $value);
            $this->assertSame($value, $body['value']);
        }
    }

    /**
     * What WPConfigTransformer::update() puts in wp-config.php for a value: var_export() unless --raw, then the line
     * goes through preg_replace() with only `$` escaped.
     */
    private static function writtenByWpCli(string $value, bool $raw): string
    {
        $line = "define( 'DB_PASSWORD', 'old' );";
        $new = "define( 'DB_PASSWORD', ".($raw ? $value : var_export($value, true)).' );';
        $result = preg_replace('/'.preg_quote($line, '/').'/', str_replace('$', '\$', $new), $line);
        if (preg_match("/^define\\( 'DB_PASSWORD', (.*) \\);$/s", (string) $result, $match) !== 1) {
            self::fail("Not a define line: {$result}");
        }

        return $match[1];
    }

    /** The string a single- or double-quoted PHP literal with no variables in it stands for, as PHP itself parses it. */
    private static function phpStringLiteral(string $literal): string
    {
        $tokens = token_get_all('<?php '.$literal.';');
        $string = $tokens[1] ?? null;
        if (! is_array($string) || $string[0] !== T_CONSTANT_ENCAPSED_STRING || $string[1] !== $literal) {
            self::fail("Not one PHP string literal: {$literal}");
        }
        $body = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? str_replace(['\\\\', "\\'"], ['\\', "'"], $body)
            : stripcslashes($body);
    }

    /** Deleting the database login, ABSPATH or $table_prefix took the site down with HTTP 500 and lost the password. */
    public function test_delete_refuses_an_entry_wordpress_cannot_load_without(): void
    {
        $cases = [
            ['DB_PASSWORD', 'constant'], ['DB_NAME', 'constant'], ['DB_USER', 'constant'], ['DB_HOST', 'constant'],
            ['ABSPATH', 'constant'], ['table_prefix', 'variable'], ['DB_PASSWORD', 'all'], ['table_prefix', 'all'],
        ];
        foreach ($cases as [$name, $type]) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence);
            try {
                $config->delete($name, $type);
                $this->fail("{$name} ({$type}) was deleted.");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString("{$name} cannot be deleted", $e->getMessage());
            }
            $this->assertSame([], $sequence, 'WP-CLI is not run');
        }
    }

    public function test_delete_still_removes_an_entry_of_the_same_name_but_another_type(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence);

        $config->delete('table_prefix', 'constant');
        $config->delete('db_password', 'constant');

        $this->assertCount(2, $sequence);
    }

    /** A $table_prefix no table uses sent every visitor of the live site to the public WordPress installer. */
    public function test_set_refuses_a_table_prefix_no_table_of_the_site_uses(): void
    {
        foreach (['variable', 'all'] as $type) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence, [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Couldn't find any tables matching: zz_options\n"],
            ]);
            try {
                $config->set('table_prefix', 'zz_', type: $type);
                $this->fail("table_prefix ({$type}) was set.");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString('zz_options is missing', $e->getMessage());
            }
            $this->assertSame(
                [['db', 'tables', 'zz_options', '--all-tables', '--path=/home/alice/example.test/public_html']],
                $sequence,
                'wp-config.php is not written',
            );
        }
    }

    public function test_set_refuses_a_table_prefix_wordpress_does_not_allow_before_running_wp_cli(): void
    {
        foreach (['zz-', 'zz_*', "zz_\n", 'zz; DROP'] as $prefix) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence);
            try {
                $config->set('$table_prefix', $prefix, type: 'variable');
                $this->fail("table_prefix '{$prefix}' was set.");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
            }
            $this->assertSame([], $sequence);
        }
    }

    public function test_set_writes_a_table_prefix_the_sites_tables_use(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, [
            ['exit_code' => 0, 'stdout' => "zz_options\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Success: Updated the variable 'table_prefix' in the 'wp-config.php' file.\n", 'stderr' => ''],
        ]);

        $config->set('table_prefix', 'zz_', type: 'variable');

        $this->assertSame(['config', 'set', 'table_prefix', 'zz_', '--type=variable', '--path=/home/alice/example.test/public_html'], $sequence[1]);
    }

    /**
     * WordPress never reads a table_prefix constant: the prefix was written unchecked beside $table_prefix, and reading
     * table_prefix with type all failed on the two.
     */
    public function test_table_prefix_is_refused_as_a_constant_before_wp_cli_runs(): void
    {
        foreach (['table_prefix', '$table_prefix'] as $name) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence);
            try {
                $config->set($name, 'zz_');
                $this->fail("{$name} was set as a constant.");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString('type variable', $e->getMessage());
            }
            $this->assertSame([], $sequence, $name);
        }
    }

    /** Integers with a leading 0 are octal: 007 is one, and floats such as 08.5 may start with 0 too. */
    public function test_a_raw_number_php_parses_is_still_written(): void
    {
        foreach (['0', '007', '-7', '10', '08.5', '08e1', '.5', '1e3'] as $value) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence);

            $config->set('MY_CONST', $value, raw: true);

            $this->assertSame(['config', 'set', 'MY_CONST'], array_slice($sequence[0], 0, 3), $value);
            eval('$parsed = '.$value.';');
        }
    }

    /** With force, an empty or unused prefix sent every visitor of the live site to the WordPress installer. */
    public function test_create_with_force_refuses_a_prefix_no_table_of_the_live_site_uses(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "alice_wp\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "wp_\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "wp_options\n", 'stderr' => ''],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Couldn't find any tables matching: zz_options\n"],
        ]);

        try {
            $config->create(['dbname' => 'alice_wp', 'dbuser' => 'alice_u', 'dbhost' => 'db.test', 'dbprefix' => 'zz_', 'force' => true]);
            $this->fail('wp-config.php was generated with an unused prefix.');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('zz_options is missing', $e->getMessage());
        }

        $path = '--path=/home/alice/example.test/public_html';
        $this->assertSame([
            ['config', 'get', 'DB_NAME', $path],
            ['config', 'get', 'table_prefix', '--type=variable', $path],
            ['db', 'tables', 'wp_options', '--all-tables', $path],
            ['db', 'tables', 'zz_options', '--all-tables', $path],
        ], $sequence, 'config create never ran');
    }

    public function test_create_with_force_and_no_prefix_checks_wp_cli_default_one(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "alice_wp\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "site_\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "site_options\n", 'stderr' => ''],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
        ]);

        $this->expectException(WordPressException::class);
        $this->expectExceptionMessage('wp_options is missing');

        $config->create(['dbname' => 'alice_wp', 'dbuser' => 'alice_u', 'dbhost' => 'db.test', 'force' => true]);
    }

    /** WordPress accepts an empty prefix; over a live site whose tables use another one it is refused like any. */
    public function test_an_empty_table_prefix_is_checked_against_the_live_site(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "alice_wp\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "wp_\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "wp_options\n", 'stderr' => ''],
            ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
        ]);

        try {
            $config->create(['dbname' => 'alice_wp', 'dbuser' => 'alice_u', 'dbhost' => 'db.test', 'dbprefix' => '', 'force' => true]);
            $this->fail('An empty prefix was written over a live site.');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
        }
        $this->assertCount(4, $sequence);

        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "Success: Generated 'wp-config.php' file.\n", 'stderr' => ''],
        ]);
        $config->create(['dbname' => 'alice_wp', 'dbuser' => 'alice_u', 'dbhost' => 'db.test', 'dbprefix' => '']);
        $this->assertContains('--dbprefix=', $sequence[0]);
    }

    public function test_create_with_force_writes_a_prefix_the_live_sites_tables_use(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "alice_wp\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "wp_\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "wp_options\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "zz_options\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Success: Generated 'wp-config.php' file.\n", 'stderr' => ''],
        ]);

        $config->create(['dbname' => 'alice_wp', 'dbuser' => 'alice_u', 'dbhost' => 'db.test', 'dbprefix' => 'zz_', 'force' => true]);

        $this->assertSame(['config', 'create'], array_slice($sequence[4], 0, 2));
    }

    /** Another database, the same prefix or a site not installed yet: the file has no live tables to lose. */
    public function test_create_with_force_has_nothing_to_check_without_a_live_site_on_that_database(): void
    {
        foreach ([
            'no wp-config.php' => [['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: 'wp-config.php' not found.\n"]],
            'another database' => [['exit_code' => 0, 'stdout' => "alice_old\n", 'stderr' => '']],
            'the same prefix' => [['exit_code' => 0, 'stdout' => "alice_wp\n", 'stderr' => ''], ['exit_code' => 0, 'stdout' => "zz_\n", 'stderr' => '']],
            'not installed' => [
                ['exit_code' => 0, 'stdout' => "alice_wp\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "wp_\n", 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Couldn't find any tables matching: wp_options\n"],
            ],
        ] as $case => $reads) {
            $sequence = [];
            $config = $this->configWithFakeRunner($sequence, results: [
                ...$reads,
                ['exit_code' => 0, 'stdout' => "Success: Generated 'wp-config.php' file.\n", 'stderr' => ''],
            ]);

            $config->create(['dbname' => 'alice_wp', 'dbuser' => 'alice_u', 'dbhost' => 'db.test', 'dbprefix' => 'zz_', 'force' => true]);

            $this->assertCount(count($reads) + 1, $sequence, $case);
            $this->assertSame(['config', 'create'], array_slice(end($sequence), 0, 2), $case);
        }
    }

    public function test_delete_passes_argv_and_returns_body(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            results: [['exit_code' => 0, 'stdout' => "Success: Deleted the constant 'WP_DEBUG' from the 'wp-config.php' file.\n", 'stderr' => '']],
        );

        $body = $config->delete('WP_DEBUG');

        $this->assertSame(
            ['config', 'delete', 'WP_DEBUG', '--type=constant', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(['constant' => 'WP_DEBUG', 'message' => "Success: Deleted the constant 'WP_DEBUG' from the 'wp-config.php' file."], $body);
    }

    public function test_nonzero_exit_throws_with_command_output(): void
    {
        $sequence = [];
        $config = $this->configWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 1,
                'stdout' => "Error: The constant or variable 'MISSING' is not defined in the 'wp-config.php' file.",
                'stderr' => '',
            ]],
        );

        try {
            $config->get('MISSING');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertStringContainsString('MISSING', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    /**
     * @param  list<list<string>>  $sequence
     * @param  array<string, string>  $modes  path => mode set on it
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $results
     * @param  list<MysqlDatabase>  $databases
     * @param  list<MysqlUser>  $mysqlUsers
     */
    private function configWithFakeRunner(
        array &$sequence,
        array $results = [['exit_code' => 0, 'stdout' => '', 'stderr' => '']],
        ?string $path = null,
        array &$modes = [],
        array $databases = [],
        array $mysqlUsers = [],
    ): Config {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setDetails(['mysql_prefix' => 'alice_']);
        $user->setRelation('mysqlDatabases', new Collection($databases));
        $user->setRelation('mysqlUsers', new Collection($mysqlUsers));
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('fileManager')->andReturn($this->filesThatChmod($modes));
        $call = 0;
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use (&$sequence, &$call, $results): array {
                $sequence[] = $args;
                $result = $results[$call] ?? ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                $call++;

                return $result;
            });
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        return new Config(WpCli::for($user, $path));
    }

    /**
     * @param  array<string, string>  $modes
     */
    private function filesThatChmod(array &$modes): FileManager
    {
        $files = Mockery::mock(FileManager::class);
        $files->shouldReceive('chmod')->andReturnUsing(function (string $path, string $mode) use (&$modes): void {
            $modes[$path] = $mode;
        });
        $files->shouldReceive('isFile')->andReturn(false);

        return $files;
    }

    private function domain(string $documentRoot): Domain
    {
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn($documentRoot);

        return $domain;
    }
}
