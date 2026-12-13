<?php

namespace Tests\Integration\Http;

use App\Http\Controllers\SystemController;
use App\Lib\Deploy\Platform\RecipeSource\RecipeSourceSettings;
use App\Lib\Deploy\Platform\RecipeSource\RecipeStore;
use App\Lib\Http\OutboundUrl;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** GET/PUT /system/recipes, what `pae configure recipes` changes, and the `recipes` block of system/info. */
class SystemRecipesHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware();
        $this->root = sys_get_temp_dir().'/recipes-http-'.bin2hex(random_bytes(6));
        config([
            'deploy.recipes.store' => $this->root,
            'deploy.recipes.download' => '',
            'deploy.recipes.source' => '',
            'deploy.recipes.branch' => '',
        ]);
    }

    protected function tearDown(): void
    {
        RecipeStore::removeTree($this->root);
        Setting::flushCache();
        OutboundUrl::setResolverForTests(null);
        parent::tearDown();
    }

    public function test_the_defaults_are_read_back(): void
    {
        $response = $this->getJson('/api/system/recipes')->assertOk();

        $this->assertSame(['value' => true, 'source' => 'default'], array_intersect_key($response->json('data.download'), ['value' => 0, 'source' => 0]));
        $this->assertSame(RecipeSourceSettings::DEFAULT_SOURCE, $response->json('data.source.value'));
        $this->assertSame('master', $response->json('data.branch.value'));
        $this->assertNull($response->json('data.status.commit'));
    }

    public function test_a_change_is_stored_and_null_puts_the_default_back(): void
    {
        $this->putJson('/api/system/recipes', ['source' => 'https://git.example.test/go/recipes.git', 'branch' => 'go'])->assertOk();

        $this->assertSame('https://git.example.test/go/recipes.git', Setting::get('recipes_source'));
        $this->assertSame('go', $this->getJson('/api/system/recipes')->json('data.branch.value'));

        $this->putJson('/api/system/recipes', ['branch' => null])->assertOk()->assertJsonPath('data.branch.value', 'master');
    }

    public function test_turning_it_off_takes_the_downloaded_set_out_of_use(): void
    {
        $store = RecipeStore::fromConfig();
        $commit = str_repeat('d', 40);
        mkdir($store->setDirectory($commit).'/github.com/acme/app', 0755, true);
        file_put_contents($store->setDirectory($commit).'/github.com/acme/app/panelalpha.yaml', "id: acme-app\nlabel: App\nstrategy: static\n");
        $store->activate($commit);

        $this->putJson('/api/system/recipes', ['download' => false])->assertOk()->assertJsonPath('data.download.value', false);

        $this->assertNull($store->activeCommit());
        $this->assertDirectoryExists($store->setDirectory($commit));
    }

    public function test_a_source_that_is_no_http_git_url_or_a_branch_that_is_an_option_is_refused(): void
    {
        $this->putJson('/api/system/recipes', ['source' => 'file:///etc'])->assertStatus(422)->assertJsonValidationErrors('source');
        $this->putJson('/api/system/recipes', ['source' => 'https://user:secret@github.com/a/b'])->assertStatus(422)->assertJsonValidationErrors('source');
        $this->putJson('/api/system/recipes', ['branch' => '--upload-pack=x'])->assertStatus(422)->assertJsonValidationErrors('branch');
        $this->putJson('/api/system/recipes', [])->assertStatus(422);
    }

    /** The downloader clones from core, so an internal host is refused like a deploy's git_repo. */
    public function test_a_source_on_an_internal_address_is_refused(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'recipes.internal.test' ? [TestNetwork::private(7)] : []);
        foreach (['http://recipes.internal.test:2011/', 'http://'.TestNetwork::private().'/a/b.git', 'https://'.TestNetwork::container().'/a/b.git'] as $source) {
            $this->putJson('/api/system/recipes', ['source' => $source])
                ->assertStatus(422)
                ->assertJsonValidationErrors('source');
        }
        $this->assertNull(Setting::get('recipes_source'), 'a refused source is not stored');
    }

    public function test_system_info_reports_the_recipes(): void
    {
        $recipes = SystemController::recipes();

        $this->assertIsArray($recipes);
        $this->assertSame(
            ['download', 'url', 'branch', 'commit', 'checked_at', 'result', 'message', 'downloaded', 'left_out', 'local'],
            array_keys($recipes)
        );
    }
}
