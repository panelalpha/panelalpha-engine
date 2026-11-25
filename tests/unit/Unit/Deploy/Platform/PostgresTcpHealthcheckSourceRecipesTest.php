<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The postgres image's first boot initialises the database on a server that listens on its socket only, so a socket
 * pg_isready reports healthy while a service that waits for it is still refused over the network.
 */
class PostgresTcpHealthcheckSourceRecipesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function recipes(): array
    {
        return [
            'Formbricks' => ['github.com/formbricks/formbricks'],
            'Pad' => ['github.com/perpetualsoftware/pad'],
        ];
    }

    #[DataProvider('recipes')]
    public function test_postgres_is_healthy_only_once_it_accepts_network_connections(string $slug): void
    {
        $compose = Yaml::parseFile(SourceRecipes::defaultDirectory().'/'.$slug.'/overrides/docker-compose.yml');

        $test = implode(' ', (array) ($compose['services']['postgres']['healthcheck']['test'] ?? []));

        $this->assertMatchesRegularExpression('/pg_isready\s+-h\s+\S+/', $test);
    }
}
