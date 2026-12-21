<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\HeldImage;
use App\System\Project\PhpHosting\WordPress\ContainerSiteCopy;
use App\System\Project\PhpHosting\WordPress\SiteCopy;
use App\System\Projects;
use App\System\Services\Mysql;
use App\System\Services\Mysql\ImportAccount;
use App\System\Services\Mysql\Tables;
use Mockery;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Support\FakeWordPressSite;
use Tests\Support\InMemoryDatabase;
use Tests\Support\KnowsEveryImportAccount;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/** A push between two classic WordPress sites leaves the target its own wp-config.php and addresses. */
class ProjectsWordPressPushTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    /** @var list<list<string>> */
    private array $commands = [];

    /** @var (\Closure(list<string>): void)|null sees every command and database copy as it runs */
    private ?\Closure $onCommand = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-wp-push-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        Mockery::close();
        parent::tearDown();
    }

    public function test_the_target_keeps_its_wp_config_and_answers_on_its_addresses_again(): void
    {
        $this->stagingPair(withWordPress: true);
        $live = new FakeWordPressSite([], ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'], home: "{$this->root}/live");
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0'], home: "{$this->root}/stg");

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live');

        $config = '/shop.example/public_html/wp-config.php';
        $keep = Privileged::account()->copyReplacingAsAccount(2001, 2002, "{$this->root}/live/.pre-push{$config}", "{$this->root}/live{$config}");
        $this->assertContains($keep, $this->commands);
        $this->assertGreaterThan(
            array_search(['fixPermissions'], $this->commands, true),
            array_search($keep, $this->commands, true),
            'copied once the target account owns its home again',
        );
        $this->assertSame(['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'], $live->options);
        $this->assertSame([[
            'search-replace', '(//|\\\\/\\\\/)staging\\.shop\\.test(?![A-Za-z0-9.-])', '${1}shop.example',
            '--regex', '--regex-delimiter=~', '--all-tables-with-prefix', '--precise', '--skip-columns=guid',
            '--skip-plugins', '--skip-themes', '--path='.$this->root.'/live/shop.example/public_html',
        ]], $live->searchReplaces());
    }

    public function test_the_target_answers_maintenance_from_the_database_copy_until_its_addresses_are_back(): void
    {
        $this->stagingPair(withWordPress: true);
        User::findByUsernameOrFail('stg')->mysqlDatabases()->create(['database' => 'stg_wp']);
        User::findByUsernameOrFail('live')->mysqlDatabases()->create(['database' => 'live_wp']);
        $live = new FakeWordPressSite(
            ['DB_NAME' => 'live_wp', 'table_prefix' => 'wp_'],
            ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'],
            home: "{$this->root}/live",
        );
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0'], home: "{$this->root}/stg");
        $timeline = $this->timeline($live);

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live', files: false, tables: [
            ['database' => 'stg_wp', 'name' => 'wp_options'],
        ]);

        $maintenance = "{$this->root}/live/shop.example/public_html/.maintenance";
        $held = self::firstIndex($timeline->steps, static fn (array $step): bool => self::writes($step['argv'], $maintenance));
        $copied = self::firstIndex($timeline->steps, static fn (array $step): bool => $step['argv'][0] === 'copyInSitesDb');
        $released = self::firstIndex($timeline->steps, static fn (array $step): bool => self::removes($step['argv'], $maintenance));
        $this->assertNotNull($held, 'the target is put in maintenance');
        $this->assertNotNull($copied);
        $this->assertLessThan($copied, $held, 'before the pushed tables reach it');
        $this->assertNotNull($released, 'and taken out of it');
        $this->assertTrue($timeline->steps[$released]['rewritten'], 'only once the pushed tables answer on its host');
        $this->assertSame('https://shop.example', $timeline->steps[$released]['options']['home']);
    }

    public function test_a_push_with_files_keeps_the_swapped_in_wordpress_in_maintenance_until_its_addresses_are_back(): void
    {
        $this->stagingPair(withWordPress: true);
        mkdir("{$this->root}/live/.incoming/shop.example/public_html", 0777, true);
        $live = new FakeWordPressSite([], ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'], home: "{$this->root}/live");
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0'], home: "{$this->root}/stg");
        $timeline = $this->timeline($live);

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live');

        $staged = "{$this->root}/live/.incoming/shop.example/public_html/.maintenance";
        $maintenance = "{$this->root}/live/shop.example/public_html/.maintenance";
        $heldLive = self::firstIndex($timeline->steps, static fn (array $step): bool => self::writes($step['argv'], $maintenance));
        $heldStaged = self::firstIndex($timeline->steps, static fn (array $step): bool => self::writes($step['argv'], $staged));
        $swapped = self::firstIndex($timeline->steps, static fn (array $step): bool => $step['argv'] === ['fixPermissions']);
        $released = self::firstIndex($timeline->steps, static fn (array $step): bool => self::removes($step['argv'], $maintenance));
        $this->assertNotNull($heldLive, 'the running site is put in maintenance before the copy');
        $this->assertNotNull($heldStaged, 'so is the copy that replaces it');
        $this->assertNotNull($swapped);
        $this->assertLessThan($swapped, $heldStaged, 'before it is swapped in');
        $this->assertNotNull($released);
        $this->assertTrue($timeline->steps[$released]['rewritten'], 'taken out only once it answers on its own host');
    }

    /** @return object{steps: list<array{argv: list<string>, rewritten: bool, options: array<string, string>}>} */
    private function timeline(FakeWordPressSite $target): object
    {
        $timeline = new class
        {
            /** @var list<array{argv: list<string>, rewritten: bool, options: array<string, string>}> */
            public array $steps = [];
        };
        $this->onCommand = static function (array $argv) use ($timeline, $target): void {
            $timeline->steps[] = ['argv' => $argv, 'rewritten' => $target->searchReplaces() !== [], 'options' => $target->options];
        };

        return $timeline;
    }

    /**
     * @param  list<array{argv: list<string>, rewritten: bool, options: array<string, string>}>  $steps
     * @param  callable(array{argv: list<string>, rewritten: bool, options: array<string, string>}): bool  $matches
     */
    private static function firstIndex(array $steps, callable $matches): ?int
    {
        foreach ($steps as $i => $step) {
            if ($matches($step)) {
                return $i;
            }
        }

        return null;
    }

    /** @param list<string> $argv */
    private static function writes(array $argv, string $path): bool
    {
        return in_array('account.write', $argv, true) && in_array($path, $argv, true);
    }

    /** @param list<string> $argv */
    private static function removes(array $argv, string $path): bool
    {
        return in_array('account.removeIfExists', $argv, true) && in_array($path, $argv, true);
    }

    public function test_a_table_push_rewrites_only_the_pushed_wordpress_tables_under_the_targets_names(): void
    {
        $this->stagingPair(withWordPress: true);
        User::findByUsernameOrFail('stg')->mysqlDatabases()->create(['database' => 'stg_wp']);
        User::findByUsernameOrFail('live')->mysqlDatabases()->create(['database' => 'live_wp']);
        $live = new FakeWordPressSite(
            ['DB_NAME' => 'live_wp', 'table_prefix' => 'wp_'],
            ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'],
        );
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0']);

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live', files: false, tables: [
            ['database' => 'stg_wp', 'name' => 'wp_posts'],
            ['database' => 'stg_wp', 'name' => 'legacy_log'],
        ]);

        $this->assertSame(['wp_posts', '--regex'], array_slice($live->searchReplaces()[0], 3, 2));
    }

    public function test_a_multisite_target_gets_its_main_site_host_back_in_the_network_tables_first(): void
    {
        $this->stagingPair(withWordPress: true);
        $network = ['MULTISITE' => true, 'PATH_CURRENT_SITE' => '/'];
        $live = new FakeWordPressSite(
            ['DOMAIN_CURRENT_SITE' => 'shop.example', ...$network],
            ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'],
            ['table_prefix' => 'wp_'],
        );
        $staging = new FakeWordPressSite(
            ['DOMAIN_CURRENT_SITE' => 'staging.shop.test', ...$network],
            ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0'],
            ['table_prefix' => 'wp_'],
        );
        $live->networkSiteUrl = 'https://staging.shop.test/';

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live');

        $commands = array_map(static fn (array $args): string => $args[0], $live->calls);
        $this->assertLessThan(array_search('search-replace', $commands, true), array_search('db', $commands, true));
        $this->assertStringContainsString("UPDATE `wp_blogs` SET domain = 'shop.example' WHERE blog_id = 1", $live->queries[2]);
        $this->assertSame('shop.example', $live->constants['DOMAIN_CURRENT_SITE']);
    }

    public function test_a_database_push_into_a_wordpress_with_another_table_prefix_is_refused_before_anything_is_copied(): void
    {
        $this->stagingPair(withWordPress: true);
        User::findByUsernameOrFail('stg')->mysqlDatabases()->create(['database' => 'stg_wp']);
        User::findByUsernameOrFail('live')->mysqlDatabases()->create(['database' => 'live_wp']);
        $live = new FakeWordPressSite([], ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'], ['table_prefix' => 'wp2_']);
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test', 'blog_public' => '0'], ['table_prefix' => 'wp_']);

        try {
            $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live', files: false);
            $this->fail('the push should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString("table prefix 'wp_'", $e->getMessage());
            $this->assertStringContainsString("'wp2_'", $e->getMessage());
        }

        $this->assertSame([], $live->searchReplaces());
        $this->assertSame('https://shop.example', $live->options['home']);
    }

    public function test_a_container_wordpress_push_answers_on_the_targets_domain(): void
    {
        $this->stagingPair(withWordPress: false, template: 'dind');
        $pushedLive = new FakeWordPressSite(['DB_NAME' => 'wordpress'], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test']);
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test']);

        $this->projects(['live' => $pushedLive, 'stg' => $staging])->pushToApp('stg', 'live');

        $this->assertSame(['home' => 'https://shop.example', 'siteurl' => 'https://shop.example'], $pushedLive->options);
        $this->assertSame(
            ['(//|\\\\/\\\\/)staging\\.shop\\.test(?![A-Za-z0-9.-])'],
            array_column($pushedLive->searchReplaces(), 1),
        );
        $this->assertSame(['cache', 'flush'], array_slice((array) end($pushedLive->calls), 0, 2));
    }

    public function test_a_container_push_of_files_only_rewrites_nothing(): void
    {
        $this->stagingPair(withWordPress: false, template: 'dind');
        $live = new FakeWordPressSite(['DB_NAME' => 'wordpress'], ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example']);
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test', 'siteurl' => 'https://staging.shop.test']);

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live', databases: false);

        $this->assertSame([], $live->calls);
        $this->assertSame([], $staging->calls);
    }

    public function test_a_push_without_wordpress_on_the_target_runs_no_wordpress_step(): void
    {
        $this->stagingPair(withWordPress: false);

        $this->projects([])->pushToApp('stg', 'live');

        $this->assertSame([], array_filter($this->commands, static fn (array $argv): bool => in_array('setpriv', $argv, true)));
    }

    public function test_a_subdirectory_wordpress_push_keeps_the_targets_config_and_answers_on_its_own_addresses(): void
    {
        $this->subdirectoryPair();
        $live = new FakeWordPressSite([], ['home' => 'https://shop.example/blog', 'siteurl' => 'https://shop.example/blog', 'blog_public' => '1'], home: "{$this->root}/live");
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test/blog', 'siteurl' => 'https://staging.shop.test/blog', 'blog_public' => '0'], home: "{$this->root}/stg");
        $liveInstall = "{$this->root}/live/shop.example/public_html/blog";
        $stagingInstall = "{$this->root}/stg/staging.shop.test/public_html/blog";

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live');

        $keep = Privileged::account()->copyReplacingAsAccount(2001, 2002, "{$this->root}/live/.pre-push/shop.example/public_html/blog/wp-config.php", "{$liveInstall}/wp-config.php");
        $this->assertContains($keep, $this->commands);
        $this->assertSame([
            'search-replace', '(//|\\\\/\\\\/)staging\\.shop\\.test(?![A-Za-z0-9.-])', '${1}shop.example',
            '--regex', '--regex-delimiter=~', '--all-tables-with-prefix', '--precise', '--skip-columns=guid',
            '--skip-plugins', '--skip-themes', '--path='.$liveInstall,
        ], $live->searchReplaces()[0]);
        $this->assertSame(['home' => 'https://shop.example/blog', 'siteurl' => 'https://shop.example/blog', 'blog_public' => '1'], $live->options);
        $this->assertContains('--path='.$stagingInstall, $staging->calls[0], 'the source is read where its own install is');
        $this->assertContains('--path='.$liveInstall, $live->calls[0], 'the target is read where its own install is');
    }

    public function test_a_push_keeps_the_targets_config_above_its_wordpress_and_runs_wp_cli_in_the_wordpress_directory(): void
    {
        $this->subdirectoryPair(configAbove: true);
        $live = new FakeWordPressSite([], ['home' => 'https://shop.example/blog', 'siteurl' => 'https://shop.example/blog', 'blog_public' => '1'], home: "{$this->root}/live");
        $staging = new FakeWordPressSite([], ['home' => 'https://staging.shop.test/blog', 'siteurl' => 'https://staging.shop.test/blog', 'blog_public' => '0'], home: "{$this->root}/stg");
        $liveDocroot = "{$this->root}/live/shop.example/public_html";

        $this->projects(['live' => $live, 'stg' => $staging])->pushToApp('stg', 'live');

        $keep = Privileged::account()->copyReplacingAsAccount(2001, 2002, "{$this->root}/live/.pre-push/shop.example/public_html/wp-config.php", "{$liveDocroot}/wp-config.php");
        $this->assertContains($keep, $this->commands);
        $this->assertContains('--path='.$liveDocroot.'/blog', $live->searchReplaces()[0]);
        $this->assertContains('--path='."{$this->root}/stg/staging.shop.test/public_html/blog", $staging->calls[0]);
        $this->assertSame(['home' => 'https://shop.example/blog', 'siteurl' => 'https://shop.example/blog', 'blog_public' => '1'], $live->options);
    }

    /**
     * A push with files overwrites the target's home with the staging copy's, which never had the addon domain or the
     * subdomain added to the live project: their directories stay where they are, and only what the push brings
     * replaces the rest.
     */
    public function test_a_push_leaves_the_directories_of_the_targets_other_domains_where_they_are(): void
    {
        $this->stagingPair(withWordPress: false);
        $live = User::findByUsernameOrFail('live');
        foreach (['addon.test' => 'addon', 'blog.shop.example' => 'sub'] as $name => $type) {
            Domain::make(['user_id' => $live->id, 'domain' => $name, 'type' => $type, 'details' => ['document_root' => "/{$name}/public_html"]])->save();
            mkdir("{$this->root}/live/{$name}/public_html", 0777, true);
        }
        $sites = ['live' => new FakeWordPressSite([], [], home: "{$this->root}/live"), 'stg' => new FakeWordPressSite([], [], home: "{$this->root}/stg")];

        $this->projects($sites)->pushToApp('stg', 'live');

        $movedAside = array_values(array_filter(
            array_map(static fn (array $argv): array => LocalRoot::isRequest($argv) ? LocalRoot::plain($argv) : $argv, $this->commands),
            fn (array $argv): bool => ($argv[0] ?? null) === 'mv' && str_ends_with($argv[3] ?? '', '/.pre-push/'),
        ));
        $this->assertContains(['mv', '--', "{$this->root}/live/shop.example", "{$this->root}/live/.pre-push/"], $movedAside);
        $this->assertNotContains(['mv', '--', "{$this->root}/live/addon.test", "{$this->root}/live/.pre-push/"], $movedAside);
        $this->assertNotContains(['mv', '--', "{$this->root}/live/blog.shop.example", "{$this->root}/live/.pre-push/"], $movedAside);
        // Their PHP settings stay too: there is no copy aside to put back, and nothing to remove.
        foreach ($this->commands as $argv) {
            $this->assertStringNotContainsString('/live/addon.test/public_html/.user.ini', implode(' ', LocalRoot::isRequest($argv) ? LocalRoot::plain($argv) : $argv));
        }
    }

    /**
     * A main domain rename keeps the site's directory, so the source's domain no longer names it: the pushed site still
     * lands in the target's site directory, where the target's wp-config.php is put back.
     */
    public function test_a_push_from_a_project_whose_main_domain_was_renamed_lands_in_the_targets_site_directory(): void
    {
        $this->renamedPair(liveDomain: 'renamed.example', liveEntry: 'shop.example', stagingDomain: 'staging.shop.test', stagingEntry: 'staging.shop.test');

        $this->projects($this->wordPressSites())->pushToApp('live', 'stg');

        $this->assertContains(Privileged::files()->rename("{$this->root}/stg/.incoming/shop.example", "{$this->root}/stg/.incoming/staging.shop.test"), $this->commands);
        $config = '/staging.shop.test/public_html/wp-config.php';
        $this->assertContains(Privileged::account()->copyReplacingAsAccount(2003, 2004, "{$this->root}/stg/.pre-push{$config}", "{$this->root}/stg{$config}"), $this->commands);
    }

    /** The same when the target was renamed: its site directory keeps its old name, which the pushed site takes. */
    public function test_a_push_into_a_project_whose_main_domain_was_renamed_lands_in_its_site_directory(): void
    {
        $this->renamedPair(liveDomain: 'shop.example', liveEntry: 'shop.example', stagingDomain: 'renamed-staging.test', stagingEntry: 'staging.shop.test');

        $this->projects($this->wordPressSites())->pushToApp('live', 'stg');

        $this->assertContains(Privileged::files()->rename("{$this->root}/stg/.incoming/shop.example", "{$this->root}/stg/.incoming/staging.shop.test"), $this->commands);
        $this->assertNotContains(Privileged::files()->rename("{$this->root}/stg/.incoming/shop.example", "{$this->root}/stg/.incoming/renamed-staging.test"), $this->commands);
    }

    /** A live WordPress and its staging copy, each served from ~/<entry>/public_html, each domain possibly renamed since. */
    private function renamedPair(string $liveDomain, string $liveEntry, string $stagingDomain, string $stagingEntry): void
    {
        $live = $this->makeUser('live', ['UID' => 2001, 'GID' => 2002, 'mysql_prefix' => 'live_'], $liveDomain);
        $main = $this->makeMainDomain($live, $liveDomain);
        $main->setDocumentRoot("/{$liveEntry}/public_html");
        $main->save();
        $stg = $this->makeUser('stg', ['UID' => 2003, 'GID' => 2004, 'mysql_prefix' => 'stg_'], $stagingDomain);
        $main = $this->makeMainDomain($stg, $stagingDomain);
        $main->setDocumentRoot("/{$stagingEntry}/public_html");
        $main->save();
        $stg->staging = $live->id;
        $stg->save();
        foreach (["live/{$liveEntry}", "stg/{$stagingEntry}", "stg/.incoming/{$liveEntry}"] as $site) {
            mkdir("{$this->root}/{$site}/public_html", 0777, true);
        }
        $this->writeWordPress("{$this->root}/live/{$liveEntry}/public_html");
        $this->writeWordPress("{$this->root}/stg/{$stagingEntry}/public_html");
    }

    /** @return array<string, FakeWordPressSite> */
    private function wordPressSites(): array
    {
        return [
            'live' => new FakeWordPressSite([], ['home' => 'https://live.test', 'siteurl' => 'https://live.test', 'blog_public' => '1'], home: "{$this->root}/live"),
            'stg' => new FakeWordPressSite([], ['home' => 'https://stg.test', 'siteurl' => 'https://stg.test', 'blog_public' => '0'], home: "{$this->root}/stg"),
        ];
    }

    private function stagingPair(bool $withWordPress, ?string $template = null): void
    {
        $live = $this->makeUser('live', ['UID' => 2001, 'GID' => 2002, 'mysql_prefix' => 'live_', 'template' => $template], 'shop.example');
        $this->makeMainDomain($live, 'shop.example');
        $stg = $this->makeUser('stg', ['mysql_prefix' => 'stg_', 'template' => $template], 'staging.shop.test');
        $this->makeMainDomain($stg, 'staging.shop.test');
        $stg->staging = $live->id;
        $stg->save();
        foreach (['live/shop.example', 'stg/staging.shop.test'] as $site) {
            mkdir("{$this->root}/{$site}/public_html", 0777, true);
            if ($withWordPress) {
                $this->writeWordPress("{$this->root}/{$site}/public_html");
            }
        }
    }

    /**
     * A live WordPress in public_html/blog, with its wp-config.php there or in public_html, and its staging copy, which
     * is itself unrecorded as an install.
     */
    private function subdirectoryPair(bool $configAbove = false): void
    {
        $live = $this->makeUser('live', ['UID' => 2001, 'GID' => 2002, 'mysql_prefix' => 'live_'], 'shop.example');
        $this->makeMainDomain($live, 'shop.example');
        $live->app_path = "{$this->root}/live/shop.example/public_html/blog";
        $live->save();
        $stg = $this->makeUser('stg', ['mysql_prefix' => 'stg_'], 'staging.shop.test');
        $this->makeMainDomain($stg, 'staging.shop.test');
        $stg->staging = $live->id;
        $stg->save();
        foreach (['live/shop.example', 'stg/staging.shop.test'] as $site) {
            $this->writeWordPress("{$this->root}/{$site}/public_html/blog", $configAbove);
        }
    }

    private function writeWordPress(string $dir, bool $configAbove = false): void
    {
        mkdir("{$dir}/wp-includes", 0777, true);
        file_put_contents("{$dir}/wp-includes/version.php", '<?php');
        file_put_contents(($configAbove ? dirname($dir) : $dir).'/wp-config.php', '<?php');
    }

    /** @param array<string, FakeWordPressSite> $sites */
    private function projects(array $sites): Projects
    {
        $wordPress = static fn (User $user, ?string $path = null) => $sites[$user->username]->wordPress($path);

        return new class($this->system(), new SiteCopy($wordPress), new ContainerSiteCopy($wordPress)) extends Projects
        {
            public function __construct(
                System $system,
                private SiteCopy $fakeSiteCopy,
                private ContainerSiteCopy $fakeContainerSiteCopy,
            ) {
                parent::__construct($system);
            }

            protected function siteCopy(): SiteCopy
            {
                return $this->fakeSiteCopy;
            }

            protected function containerSiteCopy(): ContainerSiteCopy
            {
                return $this->fakeContainerSiteCopy;
            }
        };
    }

    private function system(): System
    {
        $commands = &$this->commands;
        $hook = function (array $argv): void {
            if ($this->onCommand !== null) {
                ($this->onCommand)($argv);
            }
        };

        return new class($this->root, $commands, $hook) extends System
        {
            /** @param list<list<string>> $commands */
            public function __construct(private string $root, private array &$commands, private \Closure $hook) {}

            public function pushRollbacksDirPath(): string
            {
                return $this->root.'/rollbacks';
            }

            public function project(User $model): Project
            {
                return new class($this->root.'/'.$model->username, $this->commands, $model, $this->hook) extends Project
                {
                    /** @param list<list<string>> $commands */
                    public function __construct(private string $home, private array &$commands, private User $user, private \Closure $hook) {}

                    public function model(): User
                    {
                        return $this->user;
                    }

                    public function homeDirPath(): string
                    {
                        return $this->home;
                    }

                    public function copyVolumesForClone(): ?CopyVolumes
                    {
                        return null;
                    }

                    public function hasUserApp(): bool
                    {
                        return false;
                    }

                    public function start(): void {}

                    public function fixPermissions(): void
                    {
                        $this->commands[] = ['fixPermissions'];
                        ($this->hook)(['fixPermissions']);
                    }

                    public function handStagedHomeToAccount(string $stagedHome): void {}

                    public function repointCopiedAppFiles(User $source): void {}

                    public function repointCopiedRunFile(User $source, ?string $path = null): void {}

                    public function holdCopiedImage(string $path): ?HeldImage
                    {
                        return null;
                    }

                    public function provideCopiedImages(?string $path = null): void {}

                    public function adoptCopiedEnvVars(User $source): void {}
                };
            }

            public function mysql(): Mysql
            {
                return new class($this->hook) extends Mysql
                {
                    use KnowsEveryImportAccount;

                    public function __construct(private \Closure $hook)
                    {
                        parent::__construct(null);
                    }

                    public function dumpToGzip(string $name, string $dest, ?string $table = null): void {}

                    public function copyInSitesDb(string $from, string $to, ?string $table, ImportAccount $account, string $failurePrefix): void
                    {
                        ($this->hook)(['copyInSitesDb', $from, $to, (string) $table]);
                    }

                    public function dropTableInSitesDb(User $owner, string $database, string $table): void {}

                    public function tables(): Tables
                    {
                        return new class extends Tables
                        {
                            public function __construct()
                            {
                                parent::__construct(new PDO('sqlite::memory:'));
                            }

                            public function exists(string $database, string $table): bool
                            {
                                return true;
                            }
                        };
                    }
                };
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                $this->commands[] = $argv;
                ($this->hook)($argv);
                $plain = is_array($cmd) && LocalRoot::isRequest($argv) ? LocalRoot::plain($argv) : $argv;
                $path = (string) end($plain);
                [$from, $to] = array_pad(array_slice($plain, -2), 2, '');
                if (is_array($cmd) && str_starts_with((string) $from, $this->root.'/') && str_starts_with((string) $to, $this->root.'/') && $argv ===Privileged::files()->rename((string) $from, (string) $to) && is_dir((string) $from)) {
                    rename((string) $from, (string) $to);
                }
                $code = match (array_slice($plain, 0, 2)) {
                    ['test', '-d'] => is_dir($path) ? 0 : 1,
                    ['test', '-e'] => file_exists($path) ? 0 : 1,
                    ['test', '-L'] => is_link($path) ? 0 : 1,
                    default => 0,
                };

                // A listing reads the test's own tree, so the home swap sees the entries there; every other command only
                // reports its outcome.
                $process = new Process(($plain[0] ?? null) === 'ls' && is_dir($path) ? ['ls', '-1A', '--', $path] : ($code === 0 ? ['true'] : ['false']));
                $process->run();

                return $process;
            }
        };
    }
}
