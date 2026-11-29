<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\ManifestException;
use PHPUnit\Framework\TestCase;

/** `resources:` of a panelalpha.yaml: what the file can get wrong fails the read, naming the key. */
class AppResourcesTest extends TestCase
{
    public function test_memory_is_read_in_megabytes(): void
    {
        $this->assertSame(4096, AppConfig::fromYaml("resources:\n  memory_mb: 4096\n")?->resources()?->memoryMb);
    }

    public function test_a_file_without_the_key_declares_nothing(): void
    {
        $this->assertNull(AppConfig::fromYaml("description: a shop\n")?->resources());
    }

    public function test_the_key_alone_is_an_app_config(): void
    {
        $this->assertNotNull(AppConfig::fromYaml("resources:\n  memory_mb: 512\n"));
    }

    public function test_a_size_with_a_unit_is_refused(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage("'resources'.memory_mb must be a whole number of MB, 1 or more");

        AppConfig::fromYaml("resources:\n  memory_mb: 4g\n");
    }

    public function test_zero_is_refused(): void
    {
        $this->expectException(ManifestException::class);

        AppConfig::fromYaml("resources:\n  memory_mb: 0\n");
    }

    public function test_an_unknown_resource_is_refused(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('unknown key(s) cpus; expected memory_mb');

        AppConfig::fromYaml("resources:\n  cpus: 2\n");
    }

    public function test_a_bare_number_is_refused(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage("'resources' must be a mapping such as {memory_mb: 2048}");

        AppConfig::fromYaml("resources: 2048\n");
    }
}
