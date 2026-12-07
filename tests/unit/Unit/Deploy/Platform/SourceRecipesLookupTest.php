<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\TestCase;

/**
 * Lookups that need no recipe tree: an empty id, and a tree that is not there.
 */
class SourceRecipesLookupTest extends TestCase
{
    protected function tearDown(): void
    {
        SourceRecipes::flush();
        parent::tearDown();
    }

    public function test_an_empty_id_names_no_recipe(): void
    {
        $this->assertNull(SourceRecipes::findById(''));
    }

    public function test_a_tree_that_is_not_there_has_no_recipes_and_skipped_none(): void
    {
        $missing = '/nonexistent/panelalpha-recipes-'.bin2hex(random_bytes(4));

        $this->assertSame([], SourceRecipes::skipped($missing));
        $this->assertSame([], SourceRecipes::directories($missing));
        $this->assertSame([], SourceRecipes::all($missing));
        $this->assertNull(SourceRecipes::findById('acme-good', $missing));
    }

    public function test_every_recipe_reads_without_the_tree_being_listed_first(): void
    {
        $fixtures = dirname(__DIR__, 3).'/fixtures/recipe-store/local';

        $this->assertSame([], SourceRecipes::skipped($fixtures));
        $this->assertNotSame([], SourceRecipes::directories($fixtures));
    }

    /** The engine ships no recipes: with no recipe store, as here, no repository has one and nothing complains. */
    public function test_without_a_recipe_store_there_are_no_recipes_and_no_complaint(): void
    {
        $this->assertSame([], SourceRecipes::roots());
        $this->assertSame([], SourceRecipes::directories());
        $this->assertSame([], SourceRecipes::all());
        $this->assertSame([], SourceRecipes::skipped());
        $this->assertNull(SourceRecipes::for('https://github.com/wordpress/wordpress'));
        $this->assertNull(SourceRecipes::directoryFor('https://github.com/wordpress/wordpress'));
    }
}
