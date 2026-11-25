<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * These recipes run a published image or read nothing from their repository's submodules, which are private (the clone
 * asks for credentials) or several GB, so the deploy fetches none of them.
 */
class SubmoduleFreeSourceRecipesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function recipes(): array
    {
        return [
            'PKVault' => ['github.com/chnapy/pkvault'],
            'ToolJet' => ['github.com/tooljet/tooljet'],
            'OneDev' => ['github.com/theonedev/onedev'],
            'OpenEMR' => ['github.com/openemr/openemr'],
            'Keeper.sh' => ['github.com/ridafkih/keeper.sh'],
            'ChronoFrame' => ['github.com/hoshinosuzumi/chronoframe'],
        ];
    }

    #[DataProvider('recipes')]
    public function test_the_recipe_fetches_no_submodule(string $slug): void
    {
        $path = SourceRecipes::defaultDirectory().'/'.$slug.'/'.AppConfig::YAML_FILENAME;

        $config = AppConfig::fromYaml((string) file_get_contents($path), $slug);

        $this->assertSame([], $config?->gitSubmodules());
    }
}
