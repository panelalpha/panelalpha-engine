<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Compose\MissingBindFiles;
use App\Lib\Deploy\Platform\AppConfig\AppConfigDirectory;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\TestCase;

/**
 * Scoold's compose file binds scoold-application.conf, which the repository leaves to the operator to create; the
 * deploy refuses a file bind with no source, so the recipe ships the file.
 */
class ScooldSourceRecipeTest extends TestCase
{
    private const URL = 'https://github.com/Erudika/scoold';

    private const PROJECT = '/home/account/project';

    /** The scoold service of upstream's docker-compose.yml. */
    private const COMPOSE = [
        'services' => [
            'scoold' => [
                'image' => 'erudikaltd/scoold:latest_stable',
                'volumes' => [
                    ['type' => 'bind', 'source' => './scoold-application.conf', 'target' => '/scoold/application.conf'],
                    ['type' => 'bind', 'source' => './para-application.conf', 'target' => '/scoold/para-application.conf'],
                ],
            ],
        ],
    ];

    public function test_the_checkout_alone_lacks_the_bound_config(): void
    {
        $this->assertSame(
            [['source' => 'scoold-application.conf', 'target' => '/scoold/application.conf']],
            $this->missingWith([]),
        );
    }

    public function test_the_recipe_ships_every_file_the_compose_file_binds(): void
    {
        $this->assertSame([], $this->missingWith($this->recipeFiles()));
    }

    /** @return list<string> */
    private function recipeFiles(): array
    {
        $dir = SourceRecipes::directoryFor(self::URL);
        $this->assertNotNull($dir, 'no recipe found for '.self::URL);
        $config = AppConfigDirectory::read(new LocalAppConfigSource, $dir, true);
        $this->assertNotNull($config);

        return array_column($config->files(), 'path');
    }

    /**
     * @param  list<string>  $added
     * @return list<array{source: string, target: string}>
     */
    private function missingWith(array $added): array
    {
        $present = ['para-application.conf', ...$added];

        return MissingBindFiles::of(
            self::COMPOSE,
            self::PROJECT,
            static fn (string $path): bool => in_array(substr($path, strlen(self::PROJECT.'/')), $present, true),
        );
    }
}
