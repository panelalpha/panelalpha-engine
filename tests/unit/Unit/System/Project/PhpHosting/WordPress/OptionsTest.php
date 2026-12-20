<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Options;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Contract for named WordPress option list/get/set operations.
 */
class OptionsTest extends TestCase
{
    /** The read `set()` makes first (`option get <name> --format=json`) for an option that holds text. */
    private const TEXT_OPTION = ['exit_code' => 0, 'stdout' => "\"old\"\n", 'stderr' => ''];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_list_returns_decoded_options_with_default_path(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner(
            $sequence,
            results: [[
                'exit_code' => 0,
                'stdout' => '[{"option_name":"siteurl","option_value":"https://example.test"},{"option_name":"blog_public","option_value":"1"}]',
                'stderr' => '',
            ]],
        );

        $body = $options->list();

        $this->assertSame(
            ['option', 'list', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertCount(2, $body);
        $this->assertSame('siteurl', $body[0]['option_name']);
    }

    public function test_get_and_set_pass_argv(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "https://example.test\n", 'stderr' => ''],
            ],
        );

        $got = $options->get('siteurl');

        $optionsOther = $this->optionsWithFakeRunner(
            $sequence,
            results: [
                self::TEXT_OPTION,
                ['exit_code' => 0, 'stdout' => "Success: Updated 'home' option.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "https://example.test\n", 'stderr' => ''],
            ],
            path: '/home/alice/other.test/public_html',
        );
        $set = $optionsOther->set('home', 'https://example.test');

        $this->assertSame(
            ['option', 'get', 'siteurl', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(['option' => 'siteurl', 'value' => 'https://example.test'], $got);
        $this->assertSame(
            ['option', 'get', 'home', '--format=json', '--path=/home/alice/other.test/public_html'],
            $sequence[1]
        );
        $this->assertSame(
            ['option', 'update', 'home', '"https://example.test"', '--format=json', '--path=/home/alice/other.test/public_html'],
            $sequence[2]
        );
        $this->assertSame('home', $set['option']);
        $this->assertSame('https://example.test', $set['value']);
    }

    /** WordPress's sanitizer refuses an empty siteurl and keeps the old one; the answer must not claim '' was stored. */
    public function test_a_value_wordpress_kept_unchanged_answers_the_stored_value(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner(
            $sequence,
            results: [
                self::TEXT_OPTION,
                ['exit_code' => 0, 'stdout' => "Success: Value passed for 'siteurl' option is unchanged.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "https://example.test\n", 'stderr' => ''],
            ],
        );

        $set = $options->set('siteurl', '');

        $this->assertSame('https://example.test', $set['value']);
        $this->assertSame(['option', 'get', 'siteurl', '--path=/home/alice/example.test/public_html'], $sequence[2]);
    }

    /** `blog_public` "banana" answered "banana" as applied while WordPress stored "0". */
    public function test_a_value_wordpress_sanitized_answers_the_stored_value(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner(
            $sequence,
            results: [
                self::TEXT_OPTION,
                ['exit_code' => 0, 'stdout' => "Success: Updated 'blog_public' option.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "0\n", 'stderr' => ''],
            ],
        );

        $set = $options->set('blog_public', 'banana');

        $this->assertSame('0', $set['value']);
        $this->assertSame(['option', 'get', 'blog_public', '--path=/home/alice/example.test/public_html'], $sequence[2]);
    }

    /** wp_options.option_name is varchar(191): MySQL would store a longer name cut short and report success. */
    public function test_a_name_longer_than_the_option_name_column_is_refused_before_wp_cli_runs(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            self::TEXT_OPTION,
            ['exit_code' => 0, 'stdout' => 'Success: Updated.', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "v\n", 'stderr' => ''],
        ]);

        $this->assertSame('v', $options->set(str_repeat('é', 191), 'v')['value']);
        try {
            $options->set(str_repeat('a', 192), 'v');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('at most 191 characters', $e->getMessage());
            $this->assertCount(3, $sequence, 'only the 191-character name reached WP-CLI (its type read, update and read-back)');
        }
    }

    public function test_a_value_starting_with_a_dash_is_stored_as_sent(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            self::TEXT_OPTION,
            ['exit_code' => 0, 'stdout' => 'Success: Updated.', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "--exec=x\n", 'stderr' => ''],
        ]);

        $set = $options->set('gmt_offset', '--exec=x');

        $this->assertSame(
            ['option', 'update', 'gmt_offset', '"--exec=x"', '--format=json', '--path=/home/alice/example.test/public_html'],
            $sequence[1]
        );
        $this->assertSame('--exec=x', $set['value']);
    }

    public function test_a_permalink_option_rebuilds_the_rewrite_rules_and_htaccess(): void
    {
        foreach (['permalink_structure', 'category_base', 'tag_base'] as $option) {
            $sequence = [];
            $this->optionsWithFakeRunner($sequence)->set($option, '/%postname%/');

            $this->assertSame(
                [
                    ['option', 'get', $option, '--format=json', '--path=/home/alice/example.test/public_html'],
                    ['option', 'update', $option, '"/%postname%/"', '--format=json', '--path=/home/alice/example.test/public_html'],
                    ['rewrite', 'flush', '--hard', '--path=/home/alice/example.test/public_html'],
                    ['option', 'get', $option, '--path=/home/alice/example.test/public_html'],
                ],
                $sequence,
                $option,
            );
        }
    }

    public function test_another_option_leaves_the_rewrite_rules_alone(): void
    {
        $sequence = [];
        $this->optionsWithFakeRunner($sequence)->set('blogname', 'Shop');

        $this->assertSame([['option', 'get'], ['option', 'update'], ['option', 'get']], array_map(fn (array $args): array => array_slice($args, 0, 2), $sequence));
    }

    public function test_a_failed_permalink_update_flushes_nothing(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [self::TEXT_OPTION, ['exit_code' => 1, 'stdout' => 'Error: nope', 'stderr' => '']]);

        try {
            $options->set('permalink_structure', '/%postname%/');
            $this->fail('Expected WordPressException');
        } catch (WordPressException) {
            $this->assertCount(2, $sequence);
        }
    }

    /** Writing an unknown theme name first would make the site answer 500 with no way for WP-CLI to put the old one back. */
    public function test_a_theme_option_naming_no_installed_theme_is_refused_before_anything_is_written(): void
    {
        foreach (['template', 'stylesheet'] as $option) {
            $sequence = [];
            $options = $this->optionsWithFakeRunner($sequence, results: [['exit_code' => 1, 'stdout' => '', 'stderr' => '']]);

            try {
                $options->set($option, 'nosuchtheme');
                $this->fail("Expected WordPressException for {$option}");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString("No installed theme is named 'nosuchtheme'", $e->getMessage());
            }
            $this->assertSame(
                [['theme', 'is-installed', 'nosuchtheme', '--skip-themes', '--skip-plugins', '--path=/home/alice/example.test/public_html']],
                $sequence,
                "{$option}: only the check ran",
            );
        }
    }

    public function test_a_theme_option_naming_an_installed_theme_is_written(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            self::TEXT_OPTION,
            ['exit_code' => 0, 'stdout' => "Success: Updated 'template' option.\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "twentytwentyfour\n", 'stderr' => ''],
        ]);

        $this->assertSame('twentytwentyfour', $options->set('template', 'twentytwentyfour')['value']);
        $this->assertSame([['theme', 'is-installed'], ['option', 'get'], ['option', 'update'], ['option', 'get']], array_map(fn (array $args): array => array_slice($args, 0, 2), $sequence));
    }

    /**
     * Two writes of one value at once; the second update_option() changed no row and WP-CLI answered
     * "Could not update option" although the option holds the value sent. That is the write done, not a 422.
     */
    public function test_a_parallel_write_of_the_same_value_is_the_write_done(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            self::TEXT_OPTION,
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Could not update option 'blog_public'."],
            ['exit_code' => 0, 'stdout' => "0\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "0\n", 'stderr' => ''],
        ]);

        $set = $options->set('blog_public', '0');

        $this->assertSame('blog_public', $set['option']);
        $this->assertSame('0', $set['value']);
        $this->assertSame("Success: Value passed for 'blog_public' option is unchanged.", $set['message']);
    }

    public function test_could_not_update_with_another_value_stored_still_fails(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            self::TEXT_OPTION,
            ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Could not update option 'blog_public'."],
            ['exit_code' => 0, 'stdout' => "1\n", 'stderr' => ''],
        ]);

        try {
            $options->set('blog_public', '0');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertStringContainsString("Could not update option 'blog_public'", $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
            $this->assertCount(3, $sequence);
        }
    }

    /**
     * `get` answered active_plugins as WP-CLI prints an array; writing that text back stored a string,
     * every plugin went inactive and the Plugins screen failed. A write over an array or an object is refused.
     */
    public function test_a_write_over_an_option_holding_an_array_or_an_object_is_refused_before_it_is_written(): void
    {
        foreach (['["akismet/akismet.php"]', '[]', '{"a":1}'] as $stored) {
            $sequence = [];
            $options = $this->optionsWithFakeRunner($sequence, results: [
                ['exit_code' => 0, 'stdout' => $stored."\n", 'stderr' => ''],
            ]);

            try {
                $options->set('active_plugins', "array (\n  0 => 'akismet/akismet.php',\n)");
                $this->fail("Expected WordPressException over {$stored}");
            } catch (WordPressException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertStringContainsString("Option 'active_plugins' holds an array or an object", $e->getMessage());
            }
            $this->assertSame(
                [['option', 'get', 'active_plugins', '--format=json', '--path=/home/alice/example.test/public_html']],
                $sequence,
                "{$stored}: only the read ran, nothing was written",
            );
        }
    }

    /** A plugin printing ahead of the JSON hid the array, and active_plugins was replaced with a string. */
    public function test_a_write_over_an_array_option_is_refused_when_a_plugin_prints_output(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "H25J5-NOISE\n[\"akismet/akismet.php\"]\n", 'stderr' => ''],
        ]);

        try {
            $options->set('active_plugins', 'x');
            $this->fail('active_plugins was overwritten with text.');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
        }
        $this->assertCount(1, $sequence, 'only the read ran, nothing was written');
    }

    public function test_a_write_over_a_text_option_still_runs_when_a_plugin_prints_output(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "H25J5-NOISE\n\"[1,2]\"\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "Success: Updated 'x' option.\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "new\n", 'stderr' => ''],
        ]);

        $this->assertSame('new', $options->set('x', 'new')['value']);
    }

    /** Reading a value and writing it back changed it: the whitespace around it was trimmed. */
    public function test_get_keeps_the_whitespace_of_the_stored_value(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => "  spaced value\n\n\n", 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "\n", 'stderr' => ''],
        ]);

        $this->assertSame("  spaced value\n\n", $options->get('x')['value']);
        $this->assertSame('', $options->get('empty')['value']);
    }

    /** A text option, a number and an option that does not exist yet are written as before. */
    public function test_a_write_over_text_a_number_or_a_missing_option_is_written(): void
    {
        foreach ([self::TEXT_OPTION, ['exit_code' => 0, 'stdout' => "5\n", 'stderr' => ''], ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Could not get 'x' option. Does it exist?"]] as $read) {
            $sequence = [];
            $options = $this->optionsWithFakeRunner($sequence, results: [
                $read,
                ['exit_code' => 0, 'stdout' => "Success: Updated 'x' option.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => "new\n", 'stderr' => ''],
            ]);

            $this->assertSame('new', $options->set('x', 'new')['value']);
            $this->assertSame([['option', 'get'], ['option', 'update'], ['option', 'get']], array_map(fn (array $args): array => array_slice($args, 0, 2), $sequence));
        }
    }

    public function test_get_nonzero_exit_throws(): void
    {
        $sequence = [];
        $options = $this->optionsWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => 'Error: Could not get option.', 'stderr' => '']],
        );

        try {
            $options->get('missing');
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Could not get option.', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    /**
     * @param  list<list<string>>  $sequence
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $results
     */
    private function optionsWithFakeRunner(
        array &$sequence,
        array $results = [['exit_code' => 0, 'stdout' => '', 'stderr' => '']],
        ?string $path = null,
    ): Options {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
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

        return new Options(WpCli::for($user, $path));
    }

    private function domain(string $documentRoot): Domain
    {
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn($documentRoot);

        return $domain;
    }
}
