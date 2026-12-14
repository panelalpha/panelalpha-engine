<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\User;
use App\System\Project\PhpHosting\WordPress\HostRewrite;
use App\System\Project\PhpHosting\WordPress\Install;
use App\System\Project\PhpHosting\WordPress\SiteCopy;
use App\System\Services\Mysql\DatabaseCopyResult;
use Mockery;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeWordPressSite;

/** A subdomain multisite's sites (`<slug>.<network host>`) follow the main site to the copy's or the push target's host. */
class SiteCopySubdomainSitesTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_copy_moves_every_subdomain_site_under_the_copy_host(): void
    {
        $copy = $this->multisite('www.shop.example');
        $copy->networkTables = $this->networkTables('www.shop.example', [
            1 => ['www.shop.example', '/'],
            2 => ['www.shop.example', '/shop/'],
            3 => ['store.shop.example', '/'],
            4 => ['mapped.example', '/'],
            5 => ['myshop.example', '/'],
        ]);

        $this->siteCopy(['stg' => $copy])->pointCopyAtItself($this->user('stg', 'staging.shop.test'), $this->copiedDatabases());

        $this->assertSame([
            1 => 'staging.shop.test',
            2 => 'staging.shop.test',
            3 => 'store.staging.shop.test',
            4 => 'mapped.example',
            5 => 'myshop.example',
        ], $this->blogHosts($copy));
        $this->assertContains(
            [HostRewrite::pattern('store.shop.example'), HostRewrite::replacement('store.staging.shop.test')],
            $this->searchReplacePairs($copy),
        );
    }

    public function test_a_push_moves_every_pushed_subdomain_site_under_the_target_host(): void
    {
        $live = $this->multisite('shop.example');
        $staging = $this->multisite('staging.shop.test');
        $staging->options = ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0'];
        $siteCopy = $this->siteCopy(['live' => $live, 'stg' => $staging]);
        $kept = $siteCopy->beforePush(
            $this->user('stg', 'staging.shop.test'),
            $this->user('live', 'shop.example'),
            new Install('/home/live', '/home/live/wp-config.php'),
            new Install('/home/stg', '/home/stg/wp-config.php'),
        );
        $live->options = $staging->options;
        $live->networkTables = $this->networkTables('staging.shop.test', [
            1 => ['staging.shop.test', '/'],
            2 => ['store.staging.shop.test', '/'],
            3 => ['mapped.example', '/'],
        ]);

        $siteCopy->afterPushedDatabase($this->user('live', 'shop.example'), $kept);

        $this->assertSame([1 => 'shop.example', 2 => 'store.shop.example', 3 => 'mapped.example'], $this->blogHosts($live));
        $this->assertContains(
            [HostRewrite::pattern('store.staging.shop.test'), HostRewrite::replacement('store.shop.example')],
            $this->searchReplacePairs($live),
        );
    }

    private function multisite(string $domain): FakeWordPressSite
    {
        $site = new FakeWordPressSite(
            [
                'DB_NAME' => 'live_wp',
                'DB_USER' => 'live_wpuser',
                'DB_PASSWORD' => 'live-secret',
                'MULTISITE' => true,
                'SUBDOMAIN_INSTALL' => true,
                'DOMAIN_CURRENT_SITE' => $domain,
                'PATH_CURRENT_SITE' => '/',
            ],
            ['home' => "https://{$domain}", 'siteurl' => "https://{$domain}", 'blog_public' => '1'],
        );
        $site->variables = ['table_prefix' => 'wp_'];

        return $site;
    }

    /** @param array<int, array{string, string}> $blogs blog_id => [host, path] */
    private function networkTables(string $networkHost, array $blogs): \PDO
    {
        $tables = new \PDO('sqlite::memory:');
        $tables->exec(
            'CREATE TABLE wp_site (id INTEGER, domain TEXT, path TEXT);'
            . 'CREATE TABLE wp_blogs (blog_id INTEGER, site_id INTEGER, domain TEXT, path TEXT);'
            . 'CREATE TABLE wp_sitemeta (site_id INTEGER, meta_key TEXT, meta_value TEXT);'
        );
        $tables->prepare('INSERT INTO wp_site VALUES (1, ?, ?)')->execute([$networkHost, '/']);
        $tables->prepare('INSERT INTO wp_sitemeta VALUES (1, ?, ?)')->execute(['siteurl', "https://{$networkHost}/"]);
        $insertBlog = $tables->prepare('INSERT INTO wp_blogs VALUES (?, 1, ?, ?)');
        foreach ($blogs as $id => [$host, $path]) {
            $insertBlog->execute([$id, $host, $path]);
        }

        return $tables;
    }

    /** @return array<int, string> blog_id => host */
    private function blogHosts(FakeWordPressSite $site): array
    {
        $rows = $site->networkTables?->query('SELECT blog_id, domain FROM wp_blogs ORDER BY blog_id')->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('strval', (array) $rows);
    }

    /** @return list<array{string, string}> each search-replace as [search, replacement] */
    private function searchReplacePairs(FakeWordPressSite $site): array
    {
        return array_map(static fn (array $args): array => [$args[1], $args[2]], $site->searchReplaces());
    }

    private function copiedDatabases(): DatabaseCopyResult
    {
        return new DatabaseCopyResult(
            ['live_wp' => 'stg_wp'],
            ['live_wpuser' => 'stg_wpuser'],
            ['stg_wpuser' => 'fresh-secret'],
        );
    }

    /** @param array<string, FakeWordPressSite> $sites username => site */
    private function siteCopy(array $sites): SiteCopy
    {
        return new SiteCopy(static fn (User $user, ?string $path = null) => $sites[$user->username]->wordPress($path));
    }

    private function user(string $username, string $domain): User
    {
        $user = new User();
        $user->username = $username;
        $user->domain = $domain;

        return $user;
    }
}
