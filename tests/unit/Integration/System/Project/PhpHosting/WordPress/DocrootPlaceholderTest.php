<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Lib\Deploy\AccountHomeRead;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\DocrootPlaceholder;
use PHPUnit\Framework\TestCase;

/**
 * A new domain's document root starts with a 43-byte `index.html` naming the domain. WordPress arriving in the folder
 * takes it away; any other `index.html` stays.
 */
class DocrootPlaceholderTest extends TestCase
{
    private string $root;

    private string $docroot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-docroot-placeholder-'.bin2hex(random_bytes(4));
        $this->docroot = $this->root.'/home/alice/shop.example.test/public_html';
        mkdir($this->docroot, 0777, true);
        AccountHomeRead::useHomesDir($this->root.'/home');
    }

    protected function tearDown(): void
    {
        AccountHomeRead::useHomesDir(null);
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_the_placeholder_a_domain_starts_with_is_removed_once_wordpress_is_in_its_folder(): void
    {
        file_put_contents($this->docroot.'/index.html', '<h1> shop.example.test </h1>');
        $files = $this->files();

        $this->assertTrue(DocrootPlaceholder::removeFrom($this->docroot, fn (): FileManager => $files));

        $this->assertSame([$this->docroot.'/index.html'], $files->removed);
    }

    public function test_an_index_html_the_customer_wrote_stays(): void
    {
        file_put_contents($this->docroot.'/index.html', "<!doctype html><title>Shop</title>\n<h1> shop.example.test </h1>\n");
        $files = $this->files();

        $this->assertFalse(DocrootPlaceholder::removeFrom($this->docroot, fn (): FileManager => $files));
        $this->assertSame([], $files->removed);
    }

    public function test_a_folder_without_an_index_html_is_left_alone(): void
    {
        $files = $this->files();

        $this->assertFalse(DocrootPlaceholder::removeFrom($this->docroot.'/', fn (): FileManager => $files));
        $this->assertSame([], $files->removed);
    }

    public function test_the_placeholder_is_told_from_any_other_page(): void
    {
        $this->assertTrue(DocrootPlaceholder::isPlaceholder('<h1> shop.example.test </h1>'));
        $this->assertTrue(DocrootPlaceholder::isPlaceholder("<h1> xn--80ak6aa92e.com </h1>\n"));
        $this->assertFalse(DocrootPlaceholder::isPlaceholder('<h1>shop.example.test</h1>'));
        $this->assertFalse(DocrootPlaceholder::isPlaceholder('<h1> shop.example.test </h1><script>x()</script>'));
        $this->assertFalse(DocrootPlaceholder::isPlaceholder(''));
    }

    /** A file manager that only notes what it was asked to remove. */
    private function files(): FileManager
    {
        return new class extends FileManager
        {
            /** @var list<string> */
            public array $removed = [];

            public function __construct() {}

            public function remove(string $path, bool $recursive = false): void
            {
                $this->removed[] = $path;
            }
        };
    }
}
