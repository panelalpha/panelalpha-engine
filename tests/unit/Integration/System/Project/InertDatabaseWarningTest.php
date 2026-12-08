<?php

namespace Tests\Integration\System\Project;

use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Platform\SourceRecipes;
use App\System\Project\Dind\Strategy\ManifestDatabase;
use Tests\Support\RecipeFixtures;
use Tests\TestCase;

/**
 * A `database:` no writer provisions must say so in the deploy
 * log. The dockerfile and generated strategies honour it now, so the warning
 * is left only where the key is still inert.
 */
class InertDatabaseWarningTest extends TestCase
{
    use RecipeFixtures;

    /** Kimai's recipe is dockerfile + `database: mysql`, now provisioned, so no warning. */
    public function test_the_kimai_recipe_is_no_longer_warned_about(): void
    {
        $dir = sys_get_temp_dir() . '/pa-kimai-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/Dockerfile', "FROM php:8.3-apache-bookworm\n");
        $this->useRecipeFixtures();
        SourceRecipes::flush();

        try {
            $decision = DetectProjectStrategy::detect($dir, 'https://github.com/kimai/kimai');
        } finally {
            @unlink($dir . '/Dockerfile');
            @rmdir($dir);
        }

        $this->assertSame('kimai', $decision['platform']);
        $this->assertSame('mysql', $decision['database']);
        $this->assertNull(ManifestDatabase::inertWarning($decision));
    }
}
