<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformSelector;
use PHPUnit\Framework\TestCase;

/**
 * What a request's `recipe` is held to before a deploy is queued: the ids a deploy pinned to it would find. With
 * nothing of the source on disk, only this engine's own.
 */
class PlatformSelectorHasRecipeTest extends TestCase
{
    public function test_an_id_no_recipe_has_is_not_found(): void
    {
        $this->assertFalse(PlatformSelector::hasRecipe('nosuchrecipe', null));
    }

    public function test_a_shipped_recipe_an_app_a_merged_id_and_railpack_are_found(): void
    {
        foreach (['php', 'compose', 'phpmyadmin', 'nextjs-export', 'railpack', ' php '] as $recipe) {
            $this->assertTrue(PlatformSelector::hasRecipe($recipe, null), $recipe);
        }
    }

    public function test_a_project_directory_that_is_not_there_holds_no_recipe_of_its_own(): void
    {
        $this->assertFalse(PlatformSelector::hasRecipe('nosuchrecipe', '/nonexistent/project'));
        $this->assertTrue(PlatformSelector::hasRecipe('php', '/nonexistent/project'));
    }
}
