<?php

namespace Tests\Integration\Deploy\Platform\AppConfig;

use App\Lib\Deploy\Platform\AppConfig\AppConfigLocator;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use Tests\TestCase;

/** An engine recipe is named in a log line by the slug it is filed under, whichever recipe tree holds it. */
class AppConfigLocatorRecipeNameTest extends TestCase
{
    private string $store = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = dirname(__DIR__, 4).'/fixtures/recipe-store';
        config(['deploy.recipes.store' => $this->store]);
    }

    public function test_an_engine_recipe_is_named_by_its_slug(): void
    {
        $this->assertSame('github.com/oupala/apaxy', AppConfigLocator::describe([
            'path' => $this->store.'/local/github.com/oupala/apaxy',
            'origin' => AppConfigLocator::ORIGIN_ENGINE,
        ]));
    }

    public function test_the_recipe_a_lookup_finds_is_named_so_too(): void
    {
        $hit = AppConfigLocator::findCandidate(new LocalAppConfigSource, '/nonexistent/project', 'https://github.com/oupala/apaxy.git');

        $this->assertSame(AppConfigLocator::ORIGIN_ENGINE, $hit['origin'] ?? null);
        $this->assertSame('github.com/oupala/apaxy', AppConfigLocator::describe($hit));
    }

    public function test_a_recipe_sits_between_the_repositorys_files_and_the_engines_pages(): void
    {
        $origins = array_map(
            AppConfigLocator::origin(...),
            AppConfigLocator::candidates('/nonexistent/project', 'https://github.com/oupala/apaxy')
        );

        $this->assertSame(['repository', 'repository', 'repository', 'engine', 'paemd', 'paemd'], $origins);
    }
}
