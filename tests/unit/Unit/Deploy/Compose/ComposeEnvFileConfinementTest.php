<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeHarden;
use PHPUnit\Framework\TestCase;

/**
 * Compose reads each `env_file:` as the account and loads its lines into the service's environment:
 * `env_file: /etc/passwd` put the account container's passwd entry into the app's `printenv`.
 * An env file may name what a bind source may name, and a removed one is reported like a removed mount.
 */
class ComposeEnvFileConfinementTest extends TestCase
{
    private const PROJECT = '/nonexistent-core-view/acct/project';

    public function test_an_env_file_outside_the_project_is_removed_and_reported(): void
    {
        $compose = ['services' => [
            'web' => ['image' => 'busybox', 'env_file' => '/etc/passwd'],
            'worker' => ['image' => 'busybox', 'env_file' => [
                '.env',
                ['path' => '/etc/shadow', 'required' => false],
                '../../etc/hosts',
                './config/app.env',
                '~/secrets.env',
            ]],
        ]];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([
            'web: env_file /etc/passwd',
            'worker: env_file /etc/shadow',
            'worker: env_file ../../etc/hosts',
            'worker: env_file ~/secrets.env',
        ], $result['removed']);
        $this->assertArrayNotHasKey('env_file', $result['compose']['services']['web']);
        $this->assertSame(['.env', './config/app.env'], $result['compose']['services']['worker']['env_file']);
    }

    public function test_an_interpolated_env_file_is_checked_for_every_value_it_can_take(): void
    {
        $compose = ['services' => ['web' => ['image' => 'busybox', 'env_file' => ['${ENV_FILE:-/etc/passwd}', '${APP_ENV:-./app.env}']]]];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame(['web: env_file ${ENV_FILE:-/etc/passwd}'], $result['removed']);
        $this->assertSame(['${APP_ENV:-./app.env}'], $result['compose']['services']['web']['env_file']);
    }

    /** The project's own files, by relative or absolute path, and the engine's `.env.panelalpha` stay. */
    public function test_env_files_in_the_project_are_kept_and_not_reported(): void
    {
        $envFiles = [
            '.env',
            ['path' => '.env.panelalpha', 'required' => false],
            'config/app.env',
            '/home/acct/project/shared.env',
        ];
        $compose = ['services' => ['web' => ['image' => 'busybox', 'env_file' => $envFiles]]];

        $result = ComposeHarden::applyReporting($compose, accountUser: 'acct', projectDir: self::PROJECT);

        $this->assertSame([], $result['removed']);
        $this->assertSame($envFiles, $result['compose']['services']['web']['env_file']);
    }
}
