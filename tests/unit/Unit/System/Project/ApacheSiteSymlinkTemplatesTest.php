<?php

namespace Tests\Unit\System\Project;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * With FollowSymLinks a link a tenant plants in its document root (`d -> /etc`, then `/d/passwd`) serves whatever the
 * web server can read behind it. A site follows a link only when the link's owner also owns its target, as the
 * LiteSpeed and OpenLiteSpeed vhosts do; links an account makes to its own files keep working, and mod_rewrite in
 * .htaccess still has the symlink option it requires.
 */
class ApacheSiteSymlinkTemplatesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        return [
            'project vhost' => ['virtualHost-apache-user.blade.php'],
            'host apache vhost' => ['virtualHost-apache.blade.php'],
            'domain template' => ['domain-apache.conf'],
        ];
    }

    #[DataProvider('templates')]
    public function test_a_site_follows_a_link_only_when_its_owner_owns_the_target(string $template): void
    {
        $blocks = $this->documentRootBlocks($template);

        $this->assertCount(2, $blocks, "{$template}: one document root block per port");
        foreach ($blocks as $block) {
            $this->assertSame(1, preg_match('/^\s*Options\s+(.+)$/m', $block, $line), "{$template} sets no Options");
            $options = preg_split('/\s+/', trim($line[1]));
            $this->assertContains('-FollowSymLinks', $options, $template);
            $this->assertContains('+SymLinksIfOwnerMatch', $options, $template);
            $this->assertNotContains('+FollowSymLinks', $options, $template);
            $this->assertNotContains('FollowSymLinks', $options, $template);
        }
    }

    /**
     * Debian's apache2.conf follows every link under /var/www, so a document root that is itself a tenant's link
     * (`/var/www/example.com -> /`) would be followed before the site's own options apply.
     */
    public function test_the_account_container_follows_no_foreign_link_on_the_way_to_a_document_root(): void
    {
        $contents = $this->template('virtualHost-apache-user.blade.php');
        preg_match_all('#<Directory /var/www>(.*?)</Directory>#s', $contents, $matches);

        $this->assertCount(2, $matches[1], 'one /var/www block per port');
        foreach ($matches[1] as $block) {
            $this->assertMatchesRegularExpression('/^\s*Options -FollowSymLinks \+SymLinksIfOwnerMatch$/m', $block);
            $this->assertMatchesRegularExpression('/^\s*AllowOverride None$/m', $block);
        }
    }

    /** @return list<string> */
    private function documentRootBlocks(string $template): array
    {
        preg_match_all(
            '#<Directory (?:/var/www|/home/\{\{ \$user \}\})\{\{ \$relative_document_root \}\}>(.*?)</Directory>#s',
            $this->template($template),
            $matches
        );

        return $matches[1];
    }

    private function template(string $template): string
    {
        return (string) file_get_contents(dirname(__DIR__, 5).'/templates/'.$template);
    }
}
