<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * VenusFactory2's docker/Dockerfile starts its runtime stage `FROM ${BASE_IMAGE}`,
 * whose default is declared between two stages — inside the frontend stage's
 * scope, not the global one — so the FROM reads an empty value and BuildKit
 * stops with "base name (${BASE_IMAGE}) should not be blank" (Monitoring rule
 * build-arg-unset). Upstream builds only through docker-compose.yaml, which
 * passes the argument.
 */
class VenusFactory2SourceRecipeTest extends TestCase
{
    private const URL = 'https://github.com/ai4protein/VenusFactory2';

    private const ARGS = ['BASE_IMAGE', 'TORCH_INDEX_URL', 'PYG_INDEX_URL'];

    public function test_the_repository_url_resolves_to_the_venusfactory_recipe(): void
    {
        $recipe = SourceRecipes::for(self::URL);

        $this->assertNotNull($recipe, 'no recipe found for '.self::URL);
        $this->assertSame('venusfactory', $recipe->id);
        $this->assertSame('dockerfile', $recipe->strategy);
        $this->assertSame(7861, $recipe->port);
    }

    /** The FROM argument the file cannot supply itself, and the CPU wheel indexes of upstream's cpu profile. */
    public function test_it_passes_the_cpu_profile_of_the_upstream_compose_file(): void
    {
        $recipe = SourceRecipes::for(self::URL);
        $this->assertNotNull($recipe);

        $this->assertEqualsCanonicalizing(self::ARGS, array_keys($recipe->buildArgs));
        foreach ($recipe->buildArgs as $name => $value) {
            $this->assertNotSame('', trim((string) $value), $name.' is empty');
        }

        $this->assertSame('ubuntu:24.04', $recipe->buildArgs['BASE_IMAGE'], 'the CPU profile builds on plain Ubuntu');
        $this->assertStringContainsString('/cpu', (string) $recipe->buildArgs['TORCH_INDEX_URL']);
        $this->assertStringContainsString('+cpu', (string) $recipe->buildArgs['PYG_INDEX_URL']);
    }

    public function test_the_generated_compose_builds_docker_dockerfile_with_the_args(): void
    {
        $recipe = SourceRecipes::for(self::URL);
        $this->assertNotNull($recipe);

        $dir = sys_get_temp_dir().'/pa-venusfactory-recipe-'.bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $decision = $recipe->describe(ProjectContext::make($dir, ProjectContext::listRootFiles($dir)));
        $service = Yaml::parse(DeployCompose::dockerfile('docker/Dockerfile', (int) $decision['port_hint'], $decision))['services']['app'];

        $this->assertSame(['7861:7861'], $service['ports']);
        $this->assertSame('docker/Dockerfile', $service['build']['dockerfile']);
        $this->assertSame('.', $service['build']['context']);
        $this->assertEqualsCanonicalizing(self::ARGS, array_keys($service['build']['args']));
    }
}
