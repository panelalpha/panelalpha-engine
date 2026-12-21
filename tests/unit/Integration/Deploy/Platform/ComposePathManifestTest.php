<?php

namespace Tests\Integration\Deploy\Platform;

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
    use OutsideTheProject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTree();
    }

    protected function tearDown(): void
    {
        $this->removeTree();
        parent::tearDown();
    }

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

    /** @param  array<string, mixed>  $probed */
    private function composePath(mixed $declared, array $probed = []): mixed
    {
        return $this->make(['compose_path' => $declared])->describe(ProjectContext::at($this->project), $probed)['compose_path'];
    }

    public function test_another_accounts_run_file_is_looked_for_below_the_project(): void
    {
        $this->assertSame(
            $this->project.$this->outside.'/docker-compose.panelalpha.yml',
            $this->composePath($this->outside.'/docker-compose.panelalpha.yml')
        );
    }

    public function test_climbing_out_stays_in_the_project(): void
    {
        $this->assertSame(
            $this->project.'/bob/project/docker-compose.panelalpha.yml',
            $this->composePath('../../bob/project/docker-compose.panelalpha.yml')
        );
    }

    public function test_a_dot_dot_hidden_in_the_middle_is_dropped(): void
    {
        $this->assertSame($this->project.'/deploy/bob/project/compose.yml', $this->composePath('deploy/../../bob/project/compose.yml'));
    }

    public function test_a_compose_file_behind_a_link_out_of_the_checkout_is_not_taken(): void
    {
        $this->inProject('docker-compose.yml', "services: {}\n");
        $this->linkInProject('deploy', $this->outside);
        $probed = ['compose_path' => $this->project.'/docker-compose.yml'];

        $this->assertSame($probed['compose_path'], $this->composePath('deploy/docker-compose.panelalpha.yml', $probed));
        $this->assertNull($this->composePath('deploy/docker-compose.panelalpha.yml'));
    }

    public function test_a_compose_file_that_is_itself_a_link_out_is_not_taken(): void
    {
        $this->linkInProject('compose.prod.yml', $this->outside.'/docker-compose.panelalpha.yml');

        $this->assertNull($this->composePath('compose.prod.yml'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function namesNoFile(): array
    {
        return [
            'the project itself' => ['/'],
            'only climbing' => ['../..'],
            'empty' => [''],
            'not a string' => [['/home/bob/project/docker-compose.panelalpha.yml']],
        ];
    }

    #[DataProvider('namesNoFile')]
    public function test_a_value_naming_no_file_keeps_what_the_probe_found(mixed $declared): void
    {
        $probed = ['compose_path' => $this->project.'/docker-compose.yml'];

        $this->assertSame($probed['compose_path'], $this->composePath($declared, $probed));
    }

    public function test_a_file_in_the_project_is_taken(): void
    {
        $this->inProject('deploy/compose.yml', "services: {}\n");

        $this->assertSame($this->project.'/deploy/compose.yml', $this->composePath('deploy/compose.yml'));
        $this->assertSame($this->project.'/deploy/compose.yml', $this->composePath('./deploy/compose.yml'));
    }

    public function test_a_file_not_written_yet_under_a_real_directory_is_taken(): void
    {
        $this->dirInProject('deploy');

        $this->assertSame($this->project.'/deploy/compose.generated.yml', $this->composePath('deploy/compose.generated.yml'));
    }

    public function test_a_null_still_clears_what_the_probe_found(): void
    {
        $this->assertNull($this->composePath(null, ['compose_path' => $this->project.'/docker-compose.yml']));
    }
}
