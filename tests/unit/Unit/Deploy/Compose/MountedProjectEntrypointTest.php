<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Platform\StageScript;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\TestNetwork;

/**
 * What a host-compiled project's container is told to run: the staged entrypoint, so the recipe's install and upgrade
 * commands (a Django `migrate` and `collectstatic`) run before the serve command.
 */
class MountedProjectEntrypointTest extends TestCase
{
    /** @param array<string, mixed> $extra */
    private function service(array $extra = []): array
    {
        $yaml = DeployCompose::framework([
            'strategy' => 'django',
            'runtime' => 'command',
            'image' => 'panelalpha/python:3.12-slim',
            'start_command' => '.venv/bin/python manage.py runserver ' . TestNetwork::ANY . ':8000',
            'env' => [],
        ] + $extra, 8000, null);

        return Yaml::parse($yaml)['services']['app'];
    }

    public function test_the_entrypoint_is_the_command_when_one_was_written(): void
    {
        $service = $this->service(['entrypoint' => StageScript::FILENAME]);

        $this->assertSame(
            ['sh', '-c', 'exec /app/' . StageScript::FILENAME],
            $service['command'],
            'the script runs install and upgrade before the serve command, so it is the command'
        );
    }

    /** Without the entrypoint the container gets the serve command alone and every other declared stage is dropped. */
    public function test_without_one_the_serve_command_runs_alone(): void
    {
        $service = $this->service();

        $this->assertSame(
            ['sh', '-c', 'exec .venv/bin/python manage.py runserver ' . TestNetwork::ANY . ':8000'],
            $service['command']
        );
    }

    /**
     * The project is still mounted and still owned by the account either way
     * -- the entrypoint changes what runs, not where or as whom.
     */
    public function test_the_mount_and_the_account_identity_survive_the_entrypoint(): void
    {
        $service = $this->service(['entrypoint' => StageScript::FILENAME, 'user' => '1009:1009']);

        $this->assertSame('/app', $service['working_dir']);
        $this->assertSame('1009:1009', $service['user']);
        $this->assertContains('8000:8000', $service['ports']);
    }

    /**
     * The host build mounts the whole checkout at /app and works in the
     * app_root, so a virtualenv built for `backend/` names
     * `/app/backend/.venv/bin/python` in every script's shebang. Mounted as
     * /app, `.venv/bin/gunicorn` is "not found"; mounted as it was built, it runs.
     */
    public function test_a_django_app_root_runs_where_its_virtualenv_was_built(): void
    {
        $service = $this->service(['entrypoint' => StageScript::FILENAME, 'app_root' => 'backend']);

        $this->assertSame(['./:/app'], $service['volumes']);
        $this->assertSame('/app/backend', $service['working_dir']);
        $this->assertSame(['sh', '-c', 'exec /app/backend/' . StageScript::FILENAME], $service['command']);
    }

    /** A Node app_root keeps the subtree as /app: node_modules holds no absolute paths. */
    public function test_a_node_app_root_is_still_mounted_as_app(): void
    {
        $yaml = DeployCompose::framework([
            'strategy' => 'nextjs',
            'runtime' => 'node',
            'start_command' => 'npm start',
            'app_root' => 'web',
            'entrypoint' => StageScript::FILENAME,
        ], 3000, null);
        $service = Yaml::parse($yaml)['services']['app'];

        $this->assertSame(['./web:/app'], $service['volumes']);
        $this->assertSame('/app', $service['working_dir']);
    }

    public function test_an_empty_entrypoint_is_not_an_entrypoint(): void
    {
        $this->assertSame(
            ['sh', '-c', 'exec .venv/bin/python manage.py runserver ' . TestNetwork::ANY . ':8000'],
            $this->service(['entrypoint' => '  '])['command']
        );
    }
}
