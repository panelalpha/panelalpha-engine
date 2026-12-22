<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\InstallProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/** A partial deploy may have installed or not; installing again over data loses it, and not at all leaves no schema. */
class InstallProgressTest extends TestCase
{
    /** @return array<string, array{?bool, string, bool, ?list<string>, string}> */
    public static function deploys(): array
    {
        $failing = "[panelalpha] install: wait-for-db\n[panelalpha] install: seed\nboom\n[panelalpha] install: seed\nboom\n";

        return [
            'never deployed' => [false, 'failed', false, ['app1'], $failing],
            'deployed' => [true, 'success', false, ['app1'], $failing],
            'deployed before' => [true, 'partial', true, ['app1'], $failing],
            'partial, install keeps failing' => [false, 'partial', false, ['app1'], $failing],
            'partial, app crashes after the install' => [true, 'partial', false, ['app1'], "[panelalpha] install: seed\n[panelalpha] start: serve\nboom\n"],
            'partial, its boot is no longer in the log' => [true, 'partial', false, ['app1'], "GET / 500\nGET / 500\n"],
            'partial, no container left' => [null, 'partial', false, [], ''],
            'partial, the daemon cannot say' => [true, 'partial', false, null, ''],
        ];
    }

    /** @param list<string>|null $containers */
    #[DataProvider('deploys')]
    public function test_whether_the_install_finished(?bool $expected, string $status, bool $before, ?array $containers, string $log): void
    {
        $model = new ModelsUser;
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'deployment_status' => $status, 'deployed_before' => $before]);
        $system = $this->createStub(System::class);
        $system->method('exec')->willReturnCallback(static function (string|array $cmd) use ($containers, $log): string {
            if (LocalRoot::action(array_values((array) $cmd)) !== 'account-docker.listContainers') {
                return $log;
            }

            return json_encode(array_map(static fn (string $id): array => ['Id' => $id, 'Names' => ["/{$id}"]], $containers ?? throw new \RuntimeException('no daemon')), JSON_THROW_ON_ERROR);
        });
        $project = $this->createStub(Dind::class);
        $project->method('userModel')->willReturn($model);
        $project->method('system')->willReturn($system);
        $project->method('username')->willReturn('alice');
        $project->method('userAppComposeProjectName')->willReturn('project');
        $project->method('accountDaemon')->willReturnCallback(static fn (): AccountDaemon => new AccountDaemon($project));

        $this->assertSame($expected, (new InstallProgress($project))->finished());
    }
}
