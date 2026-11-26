<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\PlatformManifest;
use PHPUnit\Framework\TestCase;

/** `serve:` in a recipe or an app config says how its host build is served, and nothing else is read as one. */
class ManifestServeKeyTest extends TestCase
{
    private const RECIPE = ['id' => 'site', 'label' => 'Site', 'priority' => 10, 'runtime' => 'nginx', 'port' => 8080];

    public function test_serve_is_read_as_one_of_its_values(): void
    {
        $manifest = PlatformManifest::fromArray(['serve' => 'spa'] + self::RECIPE, 'panelalpha.yaml', false);

        $this->assertSame('spa', $manifest->serve);
    }

    public function test_anything_else_fails_naming_the_values(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage("'serve' must be one of static, spa, server");

        PlatformManifest::fromArray(['serve' => 'files'] + self::RECIPE, 'panelalpha.yaml', false);
    }

    public function test_a_recipe_without_it_leaves_serving_to_the_build(): void
    {
        $this->assertNull(PlatformManifest::fromArray(self::RECIPE, 'panelalpha.yaml', false)->serve);
    }
}
