<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A single-page app answers every path that is no file with its shell: index.html, or the page the build names. */
class SpaNginxConfigTest extends TestCase
{
    public function test_the_shell_is_index_html_by_default(): void
    {
        $conf = NginxConfig::contents();

        $this->assertStringContainsString('    index index.html;', $conf);
        $this->assertStringContainsString('try_files $uri $uri/ /index.html;', $conf);
        $this->assertSame($conf, NginxConfig::spa(null));
        $this->assertSame($conf, NginxConfig::spa('index.html'));
    }

    public function test_a_named_shell_answers_the_front_page_and_every_other_route(): void
    {
        $conf = NginxConfig::spa('200.html');

        $this->assertStringContainsString('    index index.html 200.html;', $conf);
        $this->assertStringContainsString('try_files $uri $uri/ /200.html;', $conf);
        $this->assertStringNotContainsString('/index.html;', $conf);
    }

    /** @return array<string, array{string}> */
    public static function unsafeNames(): array
    {
        return [
            'nginx syntax' => ['a.html; return 301 https://example.com'],
            'a variable' => ['$request_uri'],
            'an absolute path' => ['/etc/passwd'],
            'traversal' => ['../secret.html'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function test_a_name_that_is_not_plainly_a_file_leaves_index_html(string $name): void
    {
        $this->assertSame(NginxConfig::contents(), NginxConfig::spa($name));
    }

    public function test_it_keeps_the_dotfile_refusal(): void
    {
        $this->assertStringContainsString('location ~ /\\. {', NginxConfig::spa('200.html'));
    }
}
