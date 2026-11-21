<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\AppConfig\AppConfigDirectory;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * imagegenius/docker-immich builds `FROM ${UV_IMAGE}` (and three more image
 * ARGs) with no defaults, which only upstream's CI supplies, so a plain build
 * fails at once (Monitoring rule build-arg-unset). The recipe runs the
 * published image through a replacement compose file instead.
 */
class ImagegeniusImmichSourceRecipeTest extends TestCase
{
    public function test_it_replaces_the_compose_file_with_the_pinned_published_image(): void
    {
        $config = AppConfigDirectory::read(new LocalAppConfigSource, $this->directory(), true);

        $this->assertNotNull($config);
        $this->assertNull($config->manifest());
        $this->assertSame(AppConfig::COMPOSE_REPLACE, $config->composeMode());

        $compose = Yaml::parse((string) $config->replacingCompose());
        $app = $compose['services']['app'];
        $this->assertMatchesRegularExpression('#^ghcr\.io/imagegenius/immich:\d+\.\d+\.\d+$#', $app['image']);
        $this->assertArrayNotHasKey('build', $app);
        $this->assertSame(['8080:8080'], $app['ports']);
        $this->assertSame('database', $app['environment']['DB_HOSTNAME']);
        $this->assertSame('redis', $app['environment']['REDIS_HOSTNAME']);
        $this->assertContains('photos:/photos', $app['volumes']);
        $this->assertArrayHasKey('database', $compose['volumes']);
    }

    private function directory(): string
    {
        return SourceRecipes::defaultDirectory().'/github.com/imagegenius/docker-immich';
    }
}
