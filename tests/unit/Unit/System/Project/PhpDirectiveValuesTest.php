<?php

namespace Tests\Unit\System\Project;

use App\System\Project\PhpDirectiveValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhpDirectiveValuesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function readable(): array
    {
        return [
            'size with M' => ['memory_limit', '256M'],
            'size lower-case' => ['upload_max_filesize', '64m'],
            'size in bytes' => ['post_max_size', '1048576'],
            'size with G' => ['post_max_size', '1G'],
            'no memory limit' => ['memory_limit', '-1'],
            'int' => ['max_execution_time', '120'],
            'int -1' => ['max_input_time', '-1'],
            'bool On' => ['log_errors', 'On'],
            'bool off' => ['html_errors', 'off'],
            'bool 0' => ['file_uploads', '0'],
            'bool yes' => ['short_open_tag', 'yes'],
            'bool empty' => ['expose_php', ''],
            'display_errors stderr' => ['display_errors', 'stderr'],
            'display_errors Off' => ['display_errors', 'Off'],
            'samesite' => ['session.cookie_samesite', 'Lax'],
            'timezone' => ['date.timezone', 'Europe/Warsaw'],
            'timezone any case' => ['date.timezone', 'utc'],
            'untyped directive' => ['error_reporting', 'E_ALL & ~E_DEPRECATED'],
            'unknown directive' => ['my.extension_setting', 'banana'],
            'name PHP does not know in this case' => ['Memory_Limit', 'banana'],
            'prepend in the project' => ['auto_prepend_file', '/var/www/public_html/prepend.php'],
            'append none' => ['auto_append_file', 'None'],
            'prepend empty' => ['auto_prepend_file', ''],
            'basedir the home and tmp' => ['open_basedir', '/var/www:/tmp'],
            'basedir empty' => ['open_basedir', ''],
        ];
    }

    #[DataProvider('readable')]
    public function test_a_value_php_reads_is_accepted(string $directive, string $value): void
    {
        $this->assertNull(PhpDirectiveValues::problem($directive, $value));
    }

    /** @return array<string, array{string, string, string}> */
    public static function unreadable(): array
    {
        return [
            'word as size' => ['memory_limit', 'banana', 'It takes a size'],
            'two multipliers' => ['upload_max_filesize', '64MB', 'It takes a size'],
            'empty size' => ['memory_limit', '', 'It takes a size'],
            'fraction' => ['post_max_size', '1.5G', 'It takes a size'],
            'int with unit' => ['max_execution_time', '30s', 'It takes a whole number'],
            'word as int' => ['max_input_vars', 'many', 'It takes a whole number'],
            'bool word' => ['log_errors', 'maybe', 'It takes On or Off'],
            'display_errors word' => ['display_errors', 'loud', 'stderr or stdout'],
            'samesite' => ['session.cookie_samesite', 'Sometimes', 'Strict, Lax, None'],
            'timezone' => ['date.timezone', 'Mars/Olympus', 'timezone identifier'],
            'prepend outside the project' => ['auto_prepend_file', '/nonexistent/x.php', 'a PHP file inside the project'],
            'prepend stepping out' => ['auto_prepend_file', '/var/www/../../etc/passwd', 'a PHP file inside the project'],
            'append relative' => ['auto_append_file', 'append.php', 'a PHP file inside the project'],
            'prepend the home itself' => ['auto_prepend_file', '/var/www/', 'a PHP file inside the project'],
            'basedir outside the home' => ['open_basedir', '/etc', 'holds the site\'s document root'],
            'basedir relative' => ['open_basedir', 'var/www', 'holds the site\'s document root'],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_a_value_php_cannot_read_names_the_directive_and_the_format(string $directive, string $value, string $format): void
    {
        $problem = PhpDirectiveValues::problem($directive, $value);

        $this->assertNotNull($problem);
        $this->assertStringStartsWith("{$directive}: \"{$value}\" is not a valid value.", $problem);
        $this->assertStringContainsString($format, $problem);
    }

    /** The example a refused included file is given is a path in the domain's own document root, which is accepted. */
    public function test_an_included_files_example_is_in_the_domains_document_root(): void
    {
        $problem = (string) PhpDirectiveValues::problem('auto_prepend_file', 'prepend.php', '/a.example/public_html');

        $this->assertStringContainsString('as its PHP sees it (/var/www/a.example/public_html/prepend.php)', $problem);
        $this->assertNull(PhpDirectiveValues::problem('auto_prepend_file', '/var/www/a.example/public_html/prepend.php'));
        $this->assertStringContainsString('(/var/www/<domain>/public_html/prepend.php)', (string) PhpDirectiveValues::problem('auto_append_file', 'append.php'));
    }

    /** open_basedir is judged against the domain's own document root: a sibling domain's directory does not hold it. */
    public function test_an_open_basedir_has_to_hold_the_domains_document_root(): void
    {
        $this->assertNull(PhpDirectiveValues::problem('open_basedir', '/var/www/a.example:/tmp', '/a.example/public_html'));
        $this->assertNull(PhpDirectiveValues::problem('open_basedir', '/var/www/a.example/public_html/', '/a.example/public_html'));
        $this->assertStringContainsString(
            'as its PHP sees it (/var/www/a.example/public_html)',
            (string) PhpDirectiveValues::problem('open_basedir', '/var/www/b.example', '/a.example/public_html'),
        );
        $this->assertNotNull(PhpDirectiveValues::problem('open_basedir', '/var/www/a.example/public_html2', '/a.example/public_html'));
    }

    /** Like auto_prepend_file, open_basedir names the project's own files: `/` or `/home` reach past the project. */
    public function test_an_open_basedir_directory_outside_the_home_is_refused(): void
    {
        $home = PhpDirectiveValues::phpHome('openlitespeed', 'alice');
        foreach (['/', '/home', '/home/alice2', '/usr', '/home/alice:/', '/home/alice:/etc', '/home/alice:/home/alice/../bob', '/home/alice:tmp'] as $value) {
            $this->assertStringContainsString(
                'each inside the project\'s home (/home/alice) or /tmp',
                (string) PhpDirectiveValues::problem('open_basedir', $value, '/a.example/public_html', $home),
                $value,
            );
        }
        foreach (['/home/alice', '/home/alice/:/tmp:/var/tmp', '/var/www:/home/alice/a.example/public_html', '/home/alice/a.example::/tmp/sessions'] as $value) {
            $this->assertNull(PhpDirectiveValues::problem('open_basedir', $value, '/a.example/public_html', $home), $value);
        }

        $inContainer = PhpDirectiveValues::phpHome('nginx-proxy', 'alice');
        $this->assertNotNull(PhpDirectiveValues::problem('open_basedir', '/', '/a.example/public_html', $inContainer));
        $this->assertNotNull(PhpDirectiveValues::problem('open_basedir', '/var', '/a.example/public_html', $inContainer));
        $this->assertNull(PhpDirectiveValues::problem('open_basedir', '/var/www:/tmp', '/a.example/public_html', $inContainer));
    }

    public function test_only_memory_limit_offers_no_limit(): void
    {
        $this->assertStringContainsString('-1 for no limit', (string) PhpDirectiveValues::problem('memory_limit', 'banana'));
        $this->assertStringNotContainsString('-1', (string) PhpDirectiveValues::problem('upload_max_filesize', 'banana'));
    }

    /** Only an include that names a file is looked for; one already stored is left alone, like any stored value. */
    public function test_the_included_files_to_look_for(): void
    {
        $this->assertSame(
            ['auto_prepend_file' => '/var/www/public_html/prepend.php', 'auto_append_file' => '/var/www/public_html/append.php'],
            PhpDirectiveValues::scriptsToFind([
                'auto_prepend_file' => ' /var/www/public_html/prepend.php ',
                'auto_append_file' => '/var/www/public_html/append.php',
                'memory_limit' => '256M',
            ])
        );
        $this->assertSame([], PhpDirectiveValues::scriptsToFind(['auto_prepend_file' => '', 'auto_append_file' => 'None']));
        $this->assertSame([], PhpDirectiveValues::scriptsToFind(['auto_prepend_file' => '/etc/passwd']), 'refused before, as outside the project');
        $this->assertSame([], PhpDirectiveValues::scriptsToFind(
            ['auto_prepend_file' => '/var/www/old.php'],
            ['auto_prepend_file' => '/var/www/old.php']
        ));
        $this->assertStringContainsString('"/var/www/x.php" is not a file in the project', PhpDirectiveValues::missingScript('auto_prepend_file', '/var/www/x.php'));
    }

    /**
     * Accepted without asking PHP: its own names, the typed ones, a name already stored and a dotted name of an
     * extension it does not load. (The refusals, a ProblemException, are in Integration\Php\PhpDirectivesHttpTest.)
     */
    public function test_known_stored_and_foreign_extension_names_pass(): void
    {
        PhpDirectiveValues::refuseUnknownNames(
            ['error_reporting' => 'E_ALL', 'date.timezone' => 'UTC', 'legacy_typo' => '1', 'xdebug.mode' => 'debug'],
            ['legacy_typo' => '1'],
            ['error_reporting', 'session.gc_maxlifetime'],
        );

        $this->addToAssertionCount(1);
    }

    /**
     * Let through: a name a .user.ini can set, one PHP does not know (refuseUnknownNames() decides those) and a
     * system-only one already stored as it is. (The refusal, a ProblemException, is in Integration\Php\PhpDirectivesHttpTest.)
     */
    public function test_settable_unknown_and_stored_system_only_names_pass(): void
    {
        PhpDirectiveValues::refuseSystemOnly(
            ['memory_limit' => '256M', 'upload_max_filesize' => '64M', 'xdebug.mode' => 'debug', 'disable_functions' => 'exec'],
            ['disable_functions' => 'exec'],
            ['disable_functions' => INI_SYSTEM, 'memory_limit' => INI_ALL, 'upload_max_filesize' => INI_PERDIR | INI_SYSTEM],
        );

        $this->addToAssertionCount(1);
    }

    /** PHP overflows these into a wrong value and warns on every request. */
    public function test_a_number_beyond_phps_64_bit_integer_is_refused(): void
    {
        foreach ([
            ['memory_limit', '99999999999999999999'],
            ['memory_limit', '8796093022208M'],
            ['post_max_size', '8589934592G'],
            ['max_execution_time', str_repeat('9', 10000)],
            ['max_input_time', '9223372036854775808'],
        ] as [$directive, $value]) {
            $this->assertStringStartsWith(
                "{$directive}: \"{$value}\" is too large: PHP reads it into a 64-bit number",
                (string) PhpDirectiveValues::problem($directive, $value),
                $directive
            );
        }
        foreach ([['memory_limit', '8796093022207M'], ['max_execution_time', '9223372036854775807'], ['post_max_size', '0001G']] as [$directive, $value]) {
            $this->assertNull(PhpDirectiveValues::problem($directive, $value), "{$directive}={$value}");
        }
    }

    /** The names are those of the domain's own PHP, not the engine's. */
    public function test_the_names_php_knows_are_those_of_its_own_version(): void
    {
        $engine = ['memory_limit', 'fiber.stack_size', 'zend.max_allowed_stack_size', 'error_log_mode', 'xdebug.mode'];

        $php74 = PhpDirectiveValues::namesOf('7.4', $engine);
        $this->assertContains('track_errors', $php74);
        $this->assertNotContains('fiber.stack_size', $php74);
        $this->assertNotContains('zend.max_allowed_stack_size', $php74);
        $this->assertContains('memory_limit', $php74);

        $php82 = PhpDirectiveValues::namesOf('8.2', $engine);
        $this->assertNotContains('track_errors', $php82);
        $this->assertContains('fiber.stack_size', $php82);
        $this->assertContains('error_log_mode', $php82);
        $this->assertNotContains('zend.max_allowed_stack_size', $php82);

        $this->assertSame($engine, PhpDirectiveValues::namesOf(null, $engine));

        // Accepted for 7.4; the refusal of fiber.stack_size there, a ProblemException, is in Integration\Php\PhpDirectivesHttpTest.
        PhpDirectiveValues::refuseUnknownNames(['track_errors' => 'On', 'xdebug.mode' => 'debug'], [], $php74);
        $this->addToAssertionCount(1);
    }

    /** PHP warns and keeps its default for these, so the site would keep 128M while the save said it was set. */
    public function test_a_memory_limit_php_refuses_is_refused(): void
    {
        foreach (['0', ' 0 ', '1K', '1M', '2097151', '-5', '-1M'] as $value) {
            $this->assertSame(
                "memory_limit: \"{$value}\" is not a limit PHP can use: below 2M (other than -1, no limit) PHP ignores it "
                    .'and keeps its default. Use at least 2M, or -1 for no limit.',
                PhpDirectiveValues::problem('memory_limit', $value),
                $value
            );
        }
        foreach (['-1', '2M', '2097152', '2048K', '1G', '128m'] as $value) {
            $this->assertNull(PhpDirectiveValues::problem('memory_limit', $value), $value);
        }
        $this->assertNull(PhpDirectiveValues::problem('upload_max_filesize', '0'), 'only memory_limit has a floor');
    }

    /**
     * Every vhost but the in-container Apache's (nginx-proxy without a shared PHP server) hands PHP the site's files at
     * /home/<user>/..., so open_basedir must hold that path there, not `/var/www` alone.
     */
    public function test_open_basedir_is_judged_against_the_home_the_web_server_hands_php(): void
    {
        foreach (['openlitespeed', 'litespeed', 'nginx', 'apache'] as $server) {
            $home = PhpDirectiveValues::phpHome($server, 'alice');
            $this->assertSame('/home/alice/', $home, $server);
            $this->assertNull(PhpDirectiveValues::problem('open_basedir', '/home/alice', '/a.example/public_html', $home), $server);
            $this->assertNull(PhpDirectiveValues::problem('open_basedir', '/var/www:/home/alice/a.example:/tmp', '/a.example/public_html', $home), $server);
            $this->assertStringContainsString(
                'as its PHP sees it (/home/alice/a.example/public_html)',
                (string) PhpDirectiveValues::problem('open_basedir', '/var/www', '/a.example/public_html', $home),
                $server,
            );
        }

        $inContainer = PhpDirectiveValues::phpHome('nginx-proxy', 'alice');
        $this->assertSame('/var/www/', $inContainer);
        $this->assertNull(PhpDirectiveValues::problem('open_basedir', '/var/www', '/a.example/public_html', $inContainer));
        $this->assertNotNull(PhpDirectiveValues::problem('open_basedir', '/home/alice', '/a.example/public_html', $inContainer));
    }

    /**
     * An encoding PHP does not know makes it warn at startup, and with default_charset in php.ini every site would
     * answer 500.
     */
    public function test_a_character_encoding_php_does_not_know_is_refused(): void
    {
        foreach (['default_charset', 'internal_encoding', 'input_encoding'] as $directive) {
            $this->assertSame(
                "{$directive}: \"banana\" is not a valid value. It takes a character encoding PHP knows, for example UTF-8, or an empty value.",
                PhpDirectiveValues::problem($directive, 'banana'),
            );
            $this->assertNotNull(PhpDirectiveValues::problem($directive, str_repeat('A', 5000)));
        }
        foreach (['UTF-8', 'utf8', 'ISO-8859-1', 'latin1', 'Shift_JIS', 'windows-1252', ''] as $value) {
            $this->assertNull(PhpDirectiveValues::problem('default_charset', $value), $value);
        }
    }
}
