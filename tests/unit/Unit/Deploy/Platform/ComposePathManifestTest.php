<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A repository's own manifest can carry `extra`, so its `compose_path` names a file only inside the project being
 * deployed: another account's run file, read as root, would otherwise be written into this project's own.
 */
class ComposePathManifestTest extends TestCase
{
    private const ROOT = '/home/alice/project';

    private function make(array $extra): PlatformManifest
    {
        return PlatformManifest::fromArray([
            'id' => 'compose',
            'label' => 'Docker Compose',
            'priority' => 980,
            'runtime' => 'compose',
            'detect' => ['file' => 'docker-compose.yml'],
            'commands' => [],
            'extra' => $extra,
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function outside(): array
    {
        return [
            'another account' => ['/home/bob/project/docker-compose.panelalpha.yml'],
            'climbing out' => [self::ROOT.'/../../bob/project/docker-compose.panelalpha.yml'],
            'the engine' => ['/opt/panelalpha/shared-hosting/.env'],
            'a sibling with the same start' => [self::ROOT.'-old/docker-compose.yml'],
            'relative' => ['../bob/project/docker-compose.yml'],
        ];
    }

    #[DataProvider('outside')]
    public function test_a_path_outside_the_project_is_not_taken(string $path): void
    {
        $context = ProjectContext::make(self::ROOT, []);
        $probed = ['compose_path' => self::ROOT.'/docker-compose.yml'];

        $this->assertSame(self::ROOT.'/docker-compose.yml', $this->make(['compose_path' => $path])->describe($context, $probed)['compose_path']);
        $this->assertNull($this->make(['compose_path' => $path])->describe($context)['compose_path']);
    }

    public function test_a_file_in_the_project_is_taken(): void
    {
        $context = ProjectContext::make(self::ROOT, []);
        $path = self::ROOT.'/deploy/compose.yml';

        $this->assertSame($path, $this->make(['compose_path' => $path])->describe($context)['compose_path']);
    }
}
