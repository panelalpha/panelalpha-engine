<?php

namespace Tests\Integration\Deploy\Platform\RecipeSource;

use App\Lib\Deploy\Platform\AppConfig\AppConfigLocator;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Deploy\Platform\RecipeSource\RecipeSourceSettings;
use App\Lib\Deploy\Platform\RecipeSource\RecipeStore;
use App\Lib\Deploy\Platform\RecipeSource\RecipeUpdater;
use App\Lib\Deploy\Platform\SourceRecipes;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The downloaded recipes: what a check downloads, keeps and refuses, and how lookups rank a downloaded recipe against
 * the operator's own, the shipped one and a project's own `.panelalpha/`. The repository is faked; nothing here
 * reaches the network.
 */
class RecipeUpdaterTest extends TestCase
{
    use InMemoryDatabase;

    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const C = 'cccccccccccccccccccccccccccccccccccccccc';

    private string $root = '';

    private FakeRecipeFetcher $fetcher;

    private RecipeStore $store;

    private int $now = 1_800_000_000;

    /** A repository the engine ships a recipe for, and another. */
    private string $shipped = '';

    private string $alsoShipped = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/recipe-store-'.bin2hex(random_bytes(6));
        config(['deploy.recipes.store' => $this->root, 'deploy.recipes.download' => true]);
        $this->store = RecipeStore::fromConfig();
        $this->fetcher = new FakeRecipeFetcher;
        [$this->shipped, $this->alsoShipped] = array_slice(array_keys(SourceRecipes::directories(SourceRecipes::defaultDirectory())), 0, 2);
        SourceRecipes::flush();
    }

    protected function tearDown(): void
    {
        RecipeStore::removeTree($this->root);
        SourceRecipes::flush();
        Setting::flushCache();
        parent::tearDown();
    }

    public function test_a_downloaded_recipe_replaces_the_shipped_one_for_its_repository_only(): void
    {
        $this->fetcher->publish(self::A, [$this->shipped.'/panelalpha.yaml' => $this->recipe('downloaded-one', 'Downloaded')]);

        $this->assertSame(RecipeUpdater::UPDATED, $this->updater()->run()['result']);

        $this->assertSame('Downloaded', SourceRecipes::for($this->url($this->shipped))?->label);
        $this->assertSame($this->store->setDirectory(self::A).'/'.$this->shipped, SourceRecipes::directoryFor($this->url($this->shipped)));
        $this->assertSame(SourceRecipes::defaultDirectory().'/'.$this->alsoShipped, SourceRecipes::directoryFor($this->url($this->alsoShipped)));
        $this->assertSame('downloaded-one', SourceRecipes::findById('downloaded-one')?->id);
    }

    public function test_a_recipe_only_the_download_has_is_found(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/new-app/panelalpha.yaml' => $this->recipe('acme-new-app', 'New app')]);

        $this->updater()->run();

        $this->assertSame('New app', SourceRecipes::for('https://github.com/acme/new-app.git')?->label);
        [$config, $origin] = AppConfigLocator::find(new LocalAppConfigSource, $this->emptyProject(), 'https://github.com/acme/new-app');
        $this->assertSame('New app', $config?->manifest()['label'] ?? null);
        $this->assertSame(AppConfigLocator::ORIGIN_ENGINE, $origin);
    }

    public function test_turned_off_it_downloads_nothing_and_stops_using_what_it_downloaded(): void
    {
        $this->fetcher->publish(self::A, [$this->shipped.'/panelalpha.yaml' => $this->recipe('downloaded-one', 'Downloaded')]);
        $this->updater()->run();

        (new RecipeSourceSettings)->set(['download' => false]);
        SourceRecipes::flush();

        $this->assertNotSame('Downloaded', SourceRecipes::for($this->url($this->shipped))?->label);
        $this->assertStringStartsWith(SourceRecipes::defaultDirectory(), (string) SourceRecipes::directoryFor($this->url($this->shipped)));
        $this->assertSame(RecipeUpdater::DISABLED, $this->updater()->run()['result']);
        $this->assertSame(1, $this->fetcher->heads);
        $this->assertNull($this->store->activeCommit());
    }

    public function test_turned_off_in_env_alone_the_downloaded_set_is_not_read(): void
    {
        $this->fetcher->publish(self::A, [$this->shipped.'/panelalpha.yaml' => $this->recipe('downloaded-one', 'Downloaded')]);
        $this->updater()->run();

        config(['deploy.recipes.download' => 'false']);

        $this->assertNotNull($this->store->activeCommit());
        $this->assertNotSame('Downloaded', SourceRecipes::for($this->url($this->shipped))?->label);
    }

    public function test_an_unchanged_head_downloads_nothing(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'App')]);

        $this->updater()->run();
        $second = $this->updater()->run();

        $this->assertSame(RecipeUpdater::UNCHANGED, $second['result']);
        $this->assertSame(1, $this->fetcher->fetches);
        $this->assertSame(2, $this->fetcher->heads);
        $this->assertSame(self::A, $second['commit']);
    }

    public function test_a_head_moved_back_to_a_set_kept_here_is_switched_to_without_a_download(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'First')]);
        $this->updater()->run();
        $this->fetcher->publish(self::B, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Second')]);
        $this->updater()->run();

        $this->fetcher->head = self::A;
        $this->assertSame(RecipeUpdater::UPDATED, $this->updater()->run()['result']);

        $this->assertSame(2, $this->fetcher->fetches);
        $this->assertSame('First', SourceRecipes::for('https://github.com/acme/app')?->label);
    }

    public function test_a_download_that_holds_no_recipes_keeps_the_set_in_use(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Good')]);
        $this->updater()->run();

        $this->fetcher->publish(self::B, ['README.md' => "# nothing\n", 'docs/a/b/c.md' => 'x']);
        $outcome = $this->updater()->run();

        $this->assertSame(RecipeUpdater::FAILED, $outcome['result']);
        $this->assertSame(self::A, $this->store->activeCommit());
        $this->assertDirectoryDoesNotExist($this->store->setDirectory(self::B));
        $this->assertSame([self::A], $this->setsOnDisk());
        $this->assertSame('Good', SourceRecipes::for('https://github.com/acme/app')?->label);
        $this->assertSame(RecipeUpdater::FAILED, $this->updater()->status()['result']);
    }

    public function test_a_download_linking_out_of_its_tree_is_refused_whole(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Good')]);
        $this->updater()->run();

        $this->fetcher->publish(self::B, [
            'github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Evil'),
            'github.com/acme/app/files/passwd' => '->../../../../../../../../etc/passwd',
        ]);
        $outcome = $this->updater()->run();

        $this->assertSame(RecipeUpdater::FAILED, $outcome['result']);
        $this->assertStringContainsString('links out of its own tree', $outcome['message']);
        $this->assertSame(self::A, $this->store->activeCommit());
        $this->assertSame('Good', SourceRecipes::for('https://github.com/acme/app')?->label);
    }

    public function test_a_failed_check_keeps_the_set_in_use(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Good')]);
        $this->updater()->run();

        $this->fetcher->failure = 'git ls-remote failed: could not read Username';
        $outcome = $this->updater()->run();

        $this->assertSame(RecipeUpdater::FAILED, $outcome['result']);
        $this->assertSame(self::A, $outcome['commit']);
        $this->assertSame('Good', SourceRecipes::for('https://github.com/acme/app')?->label);
        $this->assertSame(1, $this->updater()->status()['downloaded']);
    }

    public function test_an_unreadable_recipe_is_left_out_and_the_shipped_one_answers(): void
    {
        $this->fetcher->publish(self::A, [
            $this->shipped.'/panelalpha.yaml' => "id: broken\nlabel: Broken\nstrategy: no-such-strategy\n",
            'github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Good'),
        ]);

        $outcome = $this->updater()->run();

        $this->assertSame(RecipeUpdater::UPDATED, $outcome['result']);
        $this->assertArrayHasKey($this->shipped, $this->store->state()['left_out']);
        $this->assertStringStartsWith(SourceRecipes::defaultDirectory(), (string) SourceRecipes::directoryFor($this->url($this->shipped)));
        $this->assertSame('Good', SourceRecipes::for('https://github.com/acme/app')?->label);
        $this->assertSame(['downloaded' => 1, 'left_out' => 1], array_intersect_key($this->updater()->status(), ['downloaded' => 0, 'left_out' => 0]));
    }

    public function test_a_recipe_broken_by_a_new_commit_keeps_its_copy_from_the_set_before(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Working')]);
        $this->updater()->run();
        $this->fetcher->publish(self::B, [
            'github.com/acme/app/panelalpha.yaml' => "id: acme-app\nlabel: Broken\nnot_a_key: 1\n",
            'github.com/acme/other/panelalpha.yaml' => $this->recipe('acme-other', 'Other'),
        ]);

        $this->updater()->run();

        $this->assertSame(self::B, $this->store->activeCommit());
        $this->assertSame('Working', SourceRecipes::for('https://github.com/acme/app')?->label);
        $this->assertSame('Other', SourceRecipes::for('https://github.com/acme/other')?->label);
    }

    public function test_a_recipe_with_a_link_inside_is_left_out(): void
    {
        $this->fetcher->publish(self::A, [
            'github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'App'),
            'github.com/acme/app/files/a.txt' => 'a',
            'github.com/acme/app/files/b.txt' => '->a.txt',
            'github.com/acme/fine/panelalpha.yaml' => $this->recipe('acme-fine', 'Fine'),
        ]);

        $this->updater()->run();

        $this->assertNull(SourceRecipes::directoryFor('https://github.com/acme/app'));
        $this->assertSame('Fine', SourceRecipes::for('https://github.com/acme/fine')?->label);
    }

    public function test_the_switch_is_a_link_readers_never_see(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'First')]);
        $this->updater()->run();
        $this->assertSame('First', SourceRecipes::for('https://github.com/acme/app')?->label);

        $this->fetcher->publish(self::B, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Second')]);
        $this->updater()->run();

        $link = $this->root.'/'.RecipeStore::CURRENT;
        $this->assertTrue(is_link($link));
        $this->assertSame(RecipeStore::SETS.'/'.self::B, readlink($link));
        $this->assertSame($this->store->setDirectory(self::B), $this->store->activeDirectory());
        $this->assertSame('Second', SourceRecipes::for('https://github.com/acme/app')?->label);
        $this->assertSame('Second', SourceRecipes::findById('acme-app')?->label);
        $this->assertStringNotContainsString(RecipeStore::CURRENT, (string) SourceRecipes::directoryFor('https://github.com/acme/app'));
        $this->assertSame([], glob($this->root.'/'.RecipeStore::SETS.'/.staging-*'));
    }

    public function test_only_the_set_in_use_and_the_one_before_are_kept(): void
    {
        foreach ([self::A, self::B, self::C] as $commit) {
            $this->fetcher->publish($commit, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', $commit)]);
            $this->updater()->run();
        }

        $this->assertSame([self::B, self::C], $this->setsOnDisk());
        $this->assertSame(self::C, $this->store->activeCommit());
        $this->assertSame(self::B, $this->store->state()['previous_commit']);
    }

    public function test_a_local_recipe_wins_and_an_update_leaves_it_alone(): void
    {
        $local = $this->root.'/'.RecipeStore::LOCAL.'/github.com/acme/app';
        mkdir($local, 0755, true);
        file_put_contents($local.'/panelalpha.yaml', $this->recipe('acme-app', 'Mine'));
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Downloaded')]);

        $this->updater()->run();
        $this->fetcher->publish(self::B, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Downloaded again')]);
        $this->updater()->run();

        $this->assertSame($this->recipe('acme-app', 'Mine'), file_get_contents($local.'/panelalpha.yaml'));
        $this->assertSame('Mine', SourceRecipes::for('https://github.com/acme/app')?->label);
        $this->assertSame($local, SourceRecipes::directoryFor('https://github.com/acme/app'));
        $this->assertSame(1, $this->updater()->status()['local']);

        (new RecipeSourceSettings)->set(['download' => false]);
        $this->updater()->run();
        $this->assertSame('Mine', SourceRecipes::for('https://github.com/acme/app')?->label);
    }

    public function test_a_local_recipe_outranks_the_shipped_one(): void
    {
        $local = $this->root.'/'.RecipeStore::LOCAL.'/'.$this->shipped;
        mkdir($local, 0755, true);
        file_put_contents($local.'/panelalpha.yaml', $this->recipe('mine', 'Mine'));

        $this->assertSame('Mine', SourceRecipes::for($this->url($this->shipped))?->label);
    }

    public function test_a_projects_own_panelalpha_directory_outranks_a_downloaded_recipe(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'Downloaded')]);
        $this->updater()->run();
        $project = $this->emptyProject();
        mkdir($project.'/.panelalpha');
        file_put_contents($project.'/.panelalpha/panelalpha.yaml', $this->recipe('acme-own', 'Own'));

        $hit = AppConfigLocator::findCandidate(new LocalAppConfigSource, $project, 'https://github.com/acme/app');

        $this->assertSame(AppConfigLocator::ORIGIN_REPOSITORY, $hit['origin'] ?? null);
        $this->assertSame('Own', $hit['config']->manifest()['label'] ?? null);
    }

    public function test_the_scheduled_run_checks_once_a_day(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'App')]);
        $this->updater()->run(onlyIfDue: true);

        $this->now += 3600;
        $this->assertSame(RecipeUpdater::NOT_DUE, $this->updater()->run(onlyIfDue: true)['result']);
        $this->now += 86400;
        $this->assertSame(RecipeUpdater::UNCHANGED, $this->updater()->run(onlyIfDue: true)['result']);
        $this->assertSame(2, $this->fetcher->heads);

        (new RecipeSourceSettings)->set(['branch' => 'other']);
        $this->assertTrue($this->updater()->due());
    }

    public function test_a_second_run_waits_for_none(): void
    {
        $lock = $this->store->lock();
        $this->assertNotNull($lock);

        $this->assertSame(RecipeUpdater::BUSY, $this->updater()->run()['result']);
        $this->assertSame(0, $this->fetcher->heads);
        $this->store->unlock($lock);
    }

    public function test_status_reports_the_source_and_the_set_in_use(): void
    {
        $this->fetcher->publish(self::A, ['github.com/acme/app/panelalpha.yaml' => $this->recipe('acme-app', 'App')]);
        $this->updater()->run();

        $status = $this->updater()->status();

        $this->assertTrue($status['download']);
        $this->assertSame(RecipeSourceSettings::DEFAULT_SOURCE, $status['url']);
        $this->assertSame('master', $status['branch']);
        $this->assertSame(self::A, $status['commit']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now), $status['checked_at']);
        $this->assertSame(RecipeUpdater::UPDATED, $status['result']);
        $this->assertSame(1, $status['downloaded']);
        $this->assertSame(0, $status['local']);
        $this->assertSame(count(SourceRecipes::directories(SourceRecipes::defaultDirectory())), $status['bundled']);
    }

    private function updater(): RecipeUpdater
    {
        return new RecipeUpdater($this->store, $this->fetcher, new RecipeSourceSettings, now: fn (): int => $this->now);
    }

    private function recipe(string $id, string $label): string
    {
        return "id: {$id}\nlabel: {$label}\nstrategy: static\n";
    }

    private function url(string $slug): string
    {
        return 'https://'.$slug;
    }

    private function emptyProject(): string
    {
        $dir = $this->root.'/project-'.bin2hex(random_bytes(4));
        mkdir($dir, 0755, true);

        return $dir;
    }

    /** @return list<string> */
    private function setsOnDisk(): array
    {
        $sets = array_values(array_filter(
            scandir($this->root.'/'.RecipeStore::SETS) ?: [],
            static fn (string $e): bool => $e !== '.' && $e !== '..'
        ));
        sort($sets);

        return $sets;
    }
}
