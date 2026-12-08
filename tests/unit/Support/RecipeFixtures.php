<?php

namespace Tests\Support;

/**
 * Recipes for tests whose code looks one up by a repository's URL: the engine ships none, so a few real ones are kept
 * under fixtures/recipe-store/local/, where a lookup finds them as an operator's own.
 */
trait RecipeFixtures
{
    protected static function recipeFixtures(): string
    {
        return dirname(__DIR__).'/fixtures/recipe-store/local';
    }

    protected function useRecipeFixtures(): void
    {
        config(['deploy.recipes.store' => dirname(self::recipeFixtures())]);
    }
}
