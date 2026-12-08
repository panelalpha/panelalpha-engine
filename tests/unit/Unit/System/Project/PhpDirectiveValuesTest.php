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

    public function test_only_memory_limit_offers_no_limit(): void
    {
        $this->assertStringContainsString('-1 for no limit', (string) PhpDirectiveValues::problem('memory_limit', 'banana'));
        $this->assertStringNotContainsString('-1', (string) PhpDirectiveValues::problem('upload_max_filesize', 'banana'));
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
}
