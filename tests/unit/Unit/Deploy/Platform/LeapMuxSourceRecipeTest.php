<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Platform\AppConfig\AppConfigDirectory;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\SourceRecipes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * LeapMux's docker/Dockerfile declares every base image and tool version as an
 * ARG without a default; only upstream's Taskfile passes them, from
 * versions.env. Without them BuildKit stops at `FROM ${BASE_IMAGE}` with
 * "base name should not be blank" (Monitoring rule build-arg-unset).
 */
class LeapMuxSourceRecipeTest extends TestCase
{
    private const URL = 'https://github.com/leapmux/leapmux';

    private const ARGS = [
        'BASE_IMAGE',
        'GOLANG_VERSION',
        'NODE_VERSION',
        'BUN_VERSION',
        'BUF_VERSION',
        'TASK_VERSION',
        'S6_OVERLAY_VERSION',
    ];

    public function test_the_repository_url_resolves_to_the_leapmux_recipe(): void
    {
        $recipe = SourceRecipes::for(self::URL);

        $this->assertNotNull($recipe, 'no recipe found for '.self::URL);
        $this->assertSame('leapmux', $recipe->id);
        $this->assertSame('dockerfile', $recipe->strategy);
        $this->assertSame(4327, $recipe->port);
    }

    /** Every ARG the Dockerfile reads without a default, and nothing empty. */
    public function test_it_passes_every_build_arg_the_dockerfile_has_no_default_for(): void
    {
        $recipe = SourceRecipes::for(self::URL);
        $this->assertNotNull($recipe);

        $this->assertEqualsCanonicalizing(self::ARGS, array_keys($recipe->buildArgs));
        foreach ($recipe->buildArgs as $name => $value) {
            $this->assertNotSame('', trim((string) $value), $name.' is empty');
        }
        $this->assertMatchesRegularExpression('#^alpine:\d+\.\d+$#', (string) $recipe->buildArgs['BASE_IMAGE']);
    }

    /** The image's supervisor exits at start unless LEAPMUX_MODE names a mode. */
    public function test_it_runs_the_all_in_one_mode(): void
    {
        $config = AppConfigDirectory::read(new LocalAppConfigSource, $this->directory(), true);

        $this->assertNotNull($config);
        $this->assertSame('dev', $config->env()['LEAPMUX_MODE'] ?? null);
    }

    public function test_the_generated_compose_builds_docker_dockerfile_with_the_args(): void
    {
        $recipe = SourceRecipes::for(self::URL);
        $this->assertNotNull($recipe);

        $dir = sys_get_temp_dir().'/pa-leapmux-recipe-'.bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $decision = $recipe->describe(ProjectContext::make($dir, ProjectContext::listRootFiles($dir)));
        $service = Yaml::parse(DeployCompose::dockerfile('docker/Dockerfile', (int) $decision['port_hint'], $decision))['services']['app'];

        $this->assertSame(['4327:4327'], $service['ports']);
        $this->assertSame('docker/Dockerfile', $service['build']['dockerfile']);
        $this->assertSame('.', $service['build']['context']);
        $this->assertEqualsCanonicalizing(self::ARGS, array_keys($service['build']['args']));
    }

    private function directory(): string
    {
        return SourceRecipes::defaultDirectory().'/github.com/leapmux/leapmux';
    }
}
